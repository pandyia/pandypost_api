<?php

namespace App\Jobs;

use App\Enums\Currency;
use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionChangeStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionChange;
use App\Models\Workspace;
use App\Services\Billing\AccessLevelService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Processa os efeitos custom de um evento de webhook do Stripe (tabela Payment).
 * A sincronização da Subscription em si é feita nativamente pelo Cashier.
 *
 * NOTA: os handlers leem o payload de invoice/checkout do Stripe. Validar contra
 * eventos reais (Stripe CLI / test mode) ao ligar o gateway.
 */
class ProcessStripeWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;

    public function __construct(public array $payload) {}

    public function handle(): void
    {
        $eventId = $this->payload['id'] ?? null;

        // Idempotência (camada de cache): processa cada event.id uma única vez.
        if ($eventId && ! Cache::add("stripe:webhook:{$eventId}", true, now()->addDay())) {
            return;
        }

        $type = $this->payload['type'] ?? null;
        $object = $this->payload['data']['object'] ?? [];

        match ($type) {
            'invoice.created' => $this->upsertInvoicePayment($object, PaymentStatus::PENDING),
            'invoice.payment_succeeded' => $this->handlePaymentSucceeded($object),
            'invoice.payment_failed' => $this->handlePaymentFailed($object),
            'invoice.voided' => $this->handleInvoiceVoided($object),
            'checkout.session.expired' => $this->handleCheckoutExpired($object),
            'customer.subscription.updated' => $this->handleSubscriptionUpdated($object),
            'customer.subscription.deleted' => $this->handleSubscriptionCanceled($object),
            'subscription_schedule.completed' => $this->handleScheduleCompleted($object),
            'subscription_schedule.released', 'subscription_schedule.canceled' => $this->handleScheduleEnded($object),
            default => null,
        };
    }

    private function handlePaymentFailed(array $invoice): void
    {
        $this->upsertInvoicePayment($invoice, PaymentStatus::FAILED);

        $workspace = $this->resolveWorkspace($invoice);

        if ($workspace) {
            // Começa a inadimplência (ou mantém o início original) e recalcula a régua (spec 025).
            app(AccessLevelService::class)->markPastDue($workspace);
            app(AccessLevelService::class)->sync($workspace, 'payment_failed');
        }

        if ($workspace && ! empty($invoice['id'])) {
            app(NotificationService::class)->notifyBilling(NotificationType::PAYMENT_FAILED, $workspace, $invoice['id']);
        }
    }

    /**
     * Fatura anulada pelo staff: se não sobrou nenhuma fatura falhada, a inadimplência acaba (spec 025 RF-9).
     */
    private function handleInvoiceVoided(array $invoice): void
    {
        $this->upsertInvoicePayment($invoice, PaymentStatus::VOID);

        $workspace = $this->resolveWorkspace($invoice);

        if (! $workspace) {
            return;
        }

        $stillFailed = Payment::withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->where('status', PaymentStatus::FAILED->value)
            ->exists();

        if (! $stillFailed) {
            app(AccessLevelService::class)->clearPastDue($workspace);
        }

        app(AccessLevelService::class)->sync($workspace, 'invoice_voided');
    }

    /**
     * Avisa o cancelamento no momento em que o usuário o pede (cancel_at_period_end
     * passa de false para true). Qualquer outra atualização da assinatura é ignorada.
     */
    private function handleSubscriptionUpdated(array $subscription): void
    {
        $previous = $this->payload['data']['previous_attributes'] ?? [];

        $justScheduledCancel = ! empty($subscription['cancel_at_period_end'])
            && array_key_exists('cancel_at_period_end', $previous)
            && empty($previous['cancel_at_period_end']);

        if ($justScheduledCancel) {
            $this->handleSubscriptionCanceled($subscription);
        }

        // Troca de preço (ex.: downgrade agendado que virou no fim do ciclo): fecha a mudança pendente.
        if (array_key_exists('items', $previous)) {
            $this->closePendingChangeByPrice($subscription);
        }
    }

    /**
     * O schedule terminou: a mudança agendada foi efetivada (idempotente e tolerante à ordem dos eventos).
     */
    private function handleScheduleCompleted(array $schedule): void
    {
        $change = $this->resolvePendingChange($schedule);

        if ($change) {
            $this->applyPendingChange($change);
        }
    }

    /** O schedule foi liberado/cancelado: a mudança agendada não vai acontecer. */
    private function handleScheduleEnded(array $schedule): void
    {
        $change = $this->resolvePendingChange($schedule);

        if ($change) {
            SubscriptionChange::whereKey($change->id)
                ->where('status', SubscriptionChangeStatus::PENDING->value)
                ->update(['status' => SubscriptionChangeStatus::CANCELED->value]);
        }
    }

    /** A assinatura passou para o preço da mudança pendente: considera-a efetivada. */
    private function closePendingChangeByPrice(array $subscription): void
    {
        $items = $subscription['items']['data'] ?? [];
        $newPrice = count($items) === 1 ? ($items[0]['price']['id'] ?? null) : null;
        $workspace = $this->resolveWorkspace($subscription);

        if (! $newPrice || ! $workspace || empty($subscription['id'])) {
            return;
        }

        $change = SubscriptionChange::with('price')
            ->pending()
            ->whereHas('subscription', fn ($q) => $q->where('stripe_id', $subscription['id'])->where('workspace_id', $workspace->id))
            ->first();

        if ($change && $change->price?->gateway_price_id === $newPrice) {
            $this->applyPendingChange($change);
        }
    }

    /**
     * Mudança pendente do schedule, só se a assinatura dela pertence ao customer do evento (isolamento).
     */
    private function resolvePendingChange(array $schedule): ?SubscriptionChange
    {
        $workspace = $this->resolveWorkspace($schedule);

        if (! $workspace || empty($schedule['id'])) {
            return null;
        }

        return SubscriptionChange::with('price.plan')
            ->pending()
            ->where('stripe_schedule_id', $schedule['id'])
            ->whereHas('subscription', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->first();
    }

    /**
     * Marca como aplicada (atualização condicional: só quem vencer a corrida notifica) e avisa o workspace.
     */
    private function applyPendingChange(SubscriptionChange $change): void
    {
        $updated = SubscriptionChange::whereKey($change->id)
            ->where('status', SubscriptionChangeStatus::PENDING->value)
            ->update(['status' => SubscriptionChangeStatus::APPLIED->value]);

        if (! $updated) {
            return;
        }

        $workspace = Workspace::find($change->subscription->workspace_id);

        if ($workspace) {
            app(NotificationService::class)->notifySubscriptionChanged(
                $workspace,
                'applied',
                $change->stripe_schedule_id,
                (string) $change->price?->plan?->name,
            );
        }
    }

    /**
     * A chave de idempotência é o id da assinatura: o aviso do pedido de cancelamento
     * e o do fim do período (subscription.deleted) viram uma única notificação.
     */
    private function handleSubscriptionCanceled(array $subscription): void
    {
        $workspace = $this->resolveWorkspace($subscription);

        if ($workspace && ! empty($subscription['id'])) {
            app(NotificationService::class)->notifyBilling(NotificationType::SUBSCRIPTION_CANCELED, $workspace, $subscription['id']);
        }
    }

    private function handlePaymentSucceeded(array $invoice): void
    {
        $this->upsertInvoicePayment($invoice, PaymentStatus::PAID, [
            'paid_at' => $this->timestamp($invoice['status_transitions']['paid_at'] ?? null) ?? now(),
        ]);

        // Pagamento confirmado encerra a inadimplência (spec 025 RF-9).
        $workspace = $this->resolveWorkspace($invoice);

        if ($workspace) {
            app(AccessLevelService::class)->clearPastDue($workspace);
            app(AccessLevelService::class)->sync($workspace, 'payment_succeeded');
        }
    }

    /**
     * Cria/atualiza (find-or-create por gateway_invoice_id) o Payment a partir
     * de uma invoice do Stripe. Idempotente por natureza.
     */
    private function upsertInvoicePayment(array $invoice, PaymentStatus $status, array $extra = []): void
    {
        $invoiceId = $invoice['id'] ?? null;
        $workspace = $this->resolveWorkspace($invoice);

        if (! $invoiceId || ! $workspace) {
            return; // evento órfão — nada a fazer
        }

        $subscription = $this->resolveSubscription($invoice);

        DB::transaction(function () use ($invoice, $invoiceId, $workspace, $subscription, $status, $extra) {
            Payment::updateOrCreate(
                ['gateway_invoice_id' => $invoiceId],
                array_merge([
                    'workspace_id' => $workspace->id,
                    'subscription_id' => $subscription?->id,
                    'status' => $status,
                    'amount' => (int) ($invoice['amount_paid'] ?? $invoice['amount_due'] ?? 0),
                    'currency' => Currency::tryFrom($invoice['currency'] ?? '')?->value,
                    'gateway_hosted_invoice_url' => $invoice['hosted_invoice_url'] ?? null,
                    'gateway_invoice_pdf' => $invoice['invoice_pdf'] ?? null,
                    'gateway_payment_intent_id' => $invoice['payment_intent'] ?? null,
                    'period_start' => $this->timestamp($invoice['period_start'] ?? null),
                    'period_end' => $this->timestamp($invoice['period_end'] ?? null),
                ], $extra),
            );
        });
    }

    private function handleCheckoutExpired(array $session): void
    {
        $sessionId = $session['id'] ?? null;

        if (! $sessionId) {
            return;
        }

        Payment::where('gateway_checkout_session_id', $sessionId)
            ->update(['status' => PaymentStatus::EXPIRED]);
    }

    private function resolveWorkspace(array $object): ?Workspace
    {
        $customerId = $object['customer'] ?? null;

        return $customerId ? Workspace::where('stripe_id', $customerId)->first() : null;
    }

    private function resolveSubscription(array $invoice): ?Subscription
    {
        $subscriptionId = $invoice['subscription']
            ?? ($invoice['parent']['subscription_details']['subscription'] ?? null);

        return $subscriptionId ? Subscription::where('stripe_id', $subscriptionId)->first() : null;
    }

    private function timestamp(mixed $value): ?Carbon
    {
        return is_int($value) ? Carbon::createFromTimestamp($value) : null;
    }
}
