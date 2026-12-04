<?php

namespace App\Services\Billing;

use App\Enums\AccessLevel;
use App\Enums\BillingMailType;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Régua de acesso por inadimplência (spec 025). Único ponto que calcula e grava
 * `access_level`, `past_due_since`, `access_limits` e `access_modules` do workspace.
 *
 * `sync()` é idempotente e chamado por todo gatilho (webhook, checkout, troca de plano,
 * pagamento, reavaliação noturna). A inadimplência só termina por `clearPastDue()`
 * (pagamento confirmado ou fatura anulada), nunca pelo status que o gateway informa.
 */
class AccessLevelService
{
    private const DELINQUENT_STATUSES = ['past_due', 'unpaid', 'incomplete'];

    private const ENDED_STATUSES = ['canceled', 'incomplete_expired'];

    public function __construct(private readonly BillingMailService $mail) {}

    /** Marca o início da inadimplência; se já estava em curso, mantém o original. */
    public function markPastDue(Workspace $workspace, ?CarbonInterface $at = null): void
    {
        Workspace::allAccess()
            ->whereKey($workspace->id)
            ->whereNull('past_due_since')
            ->update(['past_due_since' => $at ?? now()]);

        $workspace->refresh();
    }

    /**
     * Pagamento confirmado ou anulação: encerra a inadimplência, recalcula o nível e, se a conta
     * estava restrita, avisa o owner que o acesso voltou.
     */
    public function clearPastDue(Workspace $workspace): void
    {
        $cleared = Workspace::allAccess()
            ->whereKey($workspace->id)
            ->whereNotNull('past_due_since')
            ->update(['past_due_since' => null]);

        $workspace->refresh();

        if ($cleared) {
            $this->sync($workspace, 'regularized');
        }
    }

    /**
     * Recalcula e grava o estado de acesso. `$event` é o gatilho (ex.: `subscription_deleted`).
     */
    public function sync(Workspace $workspace, ?string $event = null): Workspace
    {
        $mail = null;

        $locked = DB::transaction(function () use ($workspace, $event, &$mail) {
            $locked = Workspace::allAccess()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

            $subscription = $locked->subscription('default');
            $previous = AccessLevel::tryFrom((string) $locked->access_level) ?? AccessLevel::BLOCKED;

            $ended = $subscription && $this->isEnded($subscription);
            $since = $locked->past_due_since;

            if (! $subscription || $ended) {
                $level = AccessLevel::BLOCKED;
            } else {
                if (! $since && in_array($subscription->stripe_status, self::DELINQUENT_STATUSES, true)) {
                    $since = $this->fallbackStart($locked, $subscription);
                }

                $level = $since
                    ? AccessLevel::forDaysPastDue($this->daysSince($since))
                    : AccessLevel::FULL;
            }

            [$limits, $modules] = $level === AccessLevel::BLOCKED
                ? [$this->zeroLimits(), []]
                : $this->fromPlan($subscription);

            $locked->forceFill([
                'access_level' => $level->value,
                'past_due_since' => $since,
                'access_limits' => $limits,
                'access_modules' => $modules,
            ])->save();

            $mail = match (true) {
                $ended && ($previous !== AccessLevel::BLOCKED || $event === 'subscription_deleted') => BillingMailType::SUBSCRIPTION_CLOSED,
                ! $ended && $level !== $previous && $level->isDelinquent() => BillingMailType::forLevel($level),
                $event === 'regularized' && $level === AccessLevel::FULL && $previous->isDelinquent() => BillingMailType::ACCESS_RESTORED,
                default => null,
            };

            return $locked;
        });

        if ($mail) {
            $this->mail->send($locked, $mail);
        }

        return $locked;
    }

    /** Reavaliação noturna: desce a régua e avisa a renovação. Devolve quantos workspaces processou. */
    public function reevaluateAll(): int
    {
        $count = 0;

        Workspace::allAccess()
            ->where(fn ($q) => $q->whereHas('subscriptions')->orWhere('access_level', '!=', AccessLevel::BLOCKED->value))
            ->chunkById(100, function ($workspaces) use (&$count) {
                foreach ($workspaces as $workspace) {
                    $workspace = $this->sync($workspace, 'nightly');
                    $this->noticeRenewal($workspace);
                    $count++;
                }
            });

        return $count;
    }

    /** Avisa o owner 5 dias antes da próxima cobrança (RF-15). */
    private function noticeRenewal(Workspace $workspace): void
    {
        $subscription = $workspace->subscription('default');

        if (! $subscription || $this->isEnded($subscription) || $workspace->past_due_since) {
            return;
        }

        $next = $subscription->nextBillingAt();

        if ($next && $next->toDateString() === now()->addDays((int) config('billing.access.renewal_notice_days'))->toDateString()) {
            $this->mail->send($workspace, BillingMailType::RENEWAL_NOTICE, ['renews_at' => $next->toIso8601String()]);
        }
    }

    private function isEnded(Subscription $subscription): bool
    {
        return in_array($subscription->stripe_status, self::ENDED_STATUSES, true) || $subscription->ended();
    }

    private function daysSince(CarbonInterface $since): int
    {
        return max(0, intdiv(now()->getTimestamp() - $since->getTimestamp(), 86400));
    }

    /**
     * Início da inadimplência quando o gateway já a informa mas nenhum evento de fatura a marcou:
     * cobrança nunca paga → fim do trial (ou criação, sem trial); com fatura em aberto, agora.
     */
    private function fallbackStart(Workspace $workspace, Subscription $subscription): ?CarbonInterface
    {
        $payments = Payment::withoutGlobalScopes()->where('workspace_id', $workspace->id);

        $neverPaid = ! (clone $payments)->where('status', PaymentStatus::PAID->value)->exists();
        $hasOpenInvoice = (clone $payments)->whereIn('status', [PaymentStatus::FAILED->value, PaymentStatus::PENDING->value])->exists();

        // Já pagou e não há fatura em aberto: o status `past_due` local está defasado (o webhook que o
        // põe em dia ainda não chegou). Não reinicia a inadimplência que acabou de ser encerrada.
        if (! $neverPaid && ! $hasOpenInvoice) {
            return null;
        }

        if (! $neverPaid) {
            return now();
        }

        $trialEnd = $subscription->trial_ends_at;

        return $trialEnd && $trialEnd->isPast() ? $trialEnd : $subscription->created_at;
    }

    private function zeroLimits(): array
    {
        return ['monthly_posts' => 0, 'social_accounts' => 0];
    }

    /** Limites e módulos do plano da assinatura (cópia gravada no workspace). */
    private function fromPlan(?Subscription $subscription): array
    {
        $price = $subscription?->stripe_price
            ? Price::withTrashed()->with('plan')->where('gateway_price_id', $subscription->stripe_price)->first()
            : null;

        $plan = $price?->plan;

        return [
            [
                'monthly_posts' => $plan?->monthly_posts_limit,
                'social_accounts' => $plan?->social_accounts_limit,
            ],
            $plan?->modules ?? [],
        ];
    }
}
