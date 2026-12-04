<?php

use App\Enums\AccessLevel;
use App\Jobs\ProcessStripeWebhookJob;
use App\Models\Access;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\BillingAccessNotification;
use App\Services\Billing\AccessLevelService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Notification::fake();
});

function aclWorkspace(array $permissions = ['billing.view', 'billing.manage', 'posts.view', 'workspaces.view']): array
{
    $user = createUserWithPermissions($permissions);
    $workspace = Workspace::withoutGlobalScopes()->find($user->currentAccess->workspace_id);

    return [$user, $workspace];
}

function aclSync(Workspace $workspace, ?string $event = null): Workspace
{
    return app(AccessLevelService::class)->sync($workspace, $event);
}

function aclLevel(Workspace $workspace): string
{
    return Workspace::allAccess()->find($workspace->id)->access_level;
}

function aclWebhook(string $type, string $eventId, string $customer): void
{
    $payload = [
        'id' => $eventId,
        'type' => $type,
        'data' => ['object' => [
            'id' => 'in_acl_1',
            'customer' => $customer,
            'subscription' => 'sub_chg_1',
            'amount_paid' => 4990,
            'amount_due' => 4990,
            'currency' => 'brl',
            'status_transitions' => ['paid_at' => 1700000000],
        ]],
    ];

    (new ProcessStripeWebhookJob($payload))->handle();
}

describe('régua por tempo de inadimplência', function () {
    it('mapeia dias em nível', function (int $days, AccessLevel $expected) {
        expect(AccessLevel::forDaysPastDue($days))->toBe($expected);
    })->with([
        [0, AccessLevel::GRACE], [2, AccessLevel::GRACE],
        [3, AccessLevel::WARNING], [6, AccessLevel::WARNING],
        [7, AccessLevel::LIMITED], [13, AccessLevel::LIMITED],
        [14, AccessLevel::BLOCKED], [40, AccessLevel::BLOCKED],
    ]);
});

describe('cálculo do nível', function () {
    it('workspace sem assinatura é blocked com limites zero', function () {
        [, $workspace] = aclWorkspace();
        aclSync($workspace);
        $fresh = Workspace::allAccess()->find($workspace->id);

        expect($fresh->access_level)->toBe('blocked')
            ->and($fresh->access_limits)->toBe(['monthly_posts' => 0, 'social_accounts' => 0])
            ->and($fresh->access_modules)->toBe([]);
    });

    it('assinatura ativa em dia é full e copia os limites do plano', function () {
        [, $workspace] = aclWorkspace();
        $price = chgPrice();
        $price->plan->update(['monthly_posts_limit' => 30, 'social_accounts_limit' => 5]);
        chgSubscribe($workspace, $price);

        $fresh = Workspace::allAccess()->find($workspace->id);

        expect($fresh->access_level)->toBe('full')
            ->and($fresh->past_due_since)->toBeNull()
            ->and($fresh->access_limits)->toBe(['monthly_posts' => 30, 'social_accounts' => 5]);
    });

    it('trial é full mesmo sem cobrança iniciada', function () {
        [, $workspace] = aclWorkspace();
        chgSubscribe($workspace, chgPrice(), 'trialing');

        expect(aclLevel($workspace))->toBe('full');
    });

    it('fatura que falha inicia a inadimplência (grace) e a repetição mantém o início', function () {
        [, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl'])->save();
        chgSubscribe($workspace, chgPrice());

        $this->travelTo(now()->startOfDay()->addHours(10));
        aclWebhook('invoice.payment_failed', 'evt_f1', 'cus_acl');
        $since = Workspace::allAccess()->find($workspace->id)->past_due_since;

        $this->travel(1)->days();
        aclWebhook('invoice.payment_failed', 'evt_f2', 'cus_acl');

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('grace')
            ->and($fresh->past_due_since->equalTo($since))->toBeTrue();
    });

    it('a reavaliação desce a conta na régua e roda de novo sem mudar nada', function (int $days, string $level) {
        [, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl'])->save();
        chgSubscribe($workspace, chgPrice());
        app(AccessLevelService::class)->markPastDue($workspace);

        $this->travel($days)->days();
        app(AccessLevelService::class)->reevaluateAll();
        app(AccessLevelService::class)->reevaluateAll();

        expect(aclLevel($workspace))->toBe($level);
    })->with([[2, 'grace'], [3, 'warning'], [7, 'limited'], [14, 'blocked']]);

    it('status active do gateway NÃO apaga inadimplência em curso (caso Pix)', function () {
        [, $workspace] = aclWorkspace();
        $sub = chgSubscribe($workspace, chgPrice(), 'past_due');
        app(AccessLevelService::class)->markPastDue($workspace);

        $sub->update(['stripe_status' => 'active']);

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->past_due_since)->not->toBeNull()
            ->and($fresh->access_level)->toBe('grace');
    });

    it('past_due sem evento de fatura começa no fim do trial quando a cobrança nunca foi paga', function () {
        [, $workspace] = aclWorkspace();
        $trialEnd = now()->subDays(8)->startOfSecond();
        chgSubscribe($workspace, chgPrice(), 'past_due', ['trial_ends_at' => $trialEnd]);

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('limited')
            ->and($fresh->past_due_since->equalTo($trialEnd))->toBeTrue();
    });

    it('assinatura cancelada é blocked com limites zero', function () {
        [, $workspace] = aclWorkspace();
        $sub = chgSubscribe($workspace, chgPrice());

        $sub->update(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()]);

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('blocked')
            ->and($fresh->access_limits)->toBe(['monthly_posts' => 0, 'social_accounts' => 0]);
    });

    it('cancelamento agendado dentro do período pago segue a régua normal', function () {
        [, $workspace] = aclWorkspace();
        chgSubscribe($workspace, chgPrice(), 'active', ['ends_at' => now()->addDays(10)]);

        expect(aclLevel($workspace))->toBe('full');
    });
});

describe('encerramento da inadimplência', function () {
    it('fatura paga apaga a inadimplência e a conta volta a full', function () {
        [, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl'])->save();
        chgSubscribe($workspace, chgPrice());
        aclWebhook('invoice.payment_failed', 'evt_f', 'cus_acl');
        expect(aclLevel($workspace))->toBe('grace');

        aclWebhook('invoice.payment_succeeded', 'evt_p', 'cus_acl');

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('full')->and($fresh->past_due_since)->toBeNull();
    });

    it('fatura anulada encerra a inadimplência só se não sobrou fatura falhada', function () {
        [, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl'])->save();
        chgSubscribe($workspace, chgPrice());
        aclWebhook('invoice.payment_failed', 'evt_f', 'cus_acl');

        // Outra fatura falhada continua em aberto: anular a primeira não limpa.
        Payment::create(['workspace_id' => $workspace->id, 'status' => 'failed', 'amount' => 1, 'currency' => 'brl', 'gateway_invoice_id' => 'in_other']);
        aclWebhook('invoice.voided', 'evt_v1', 'cus_acl');
        expect(aclLevel($workspace))->toBe('grace');

        Payment::where('gateway_invoice_id', 'in_other')->update(['status' => 'void']);
        aclWebhook('invoice.voided', 'evt_v2', 'cus_acl');
        expect(aclLevel($workspace))->toBe('full');
    });
});

describe('enforcement', function () {
    function aclSetLevel(Workspace $workspace, string $level): void
    {
        Workspace::allAccess()->whereKey($workspace->id)->update(['access_level' => $level]);
    }

    it('blocked recusa a rota da conta e deixa passar as de regularização', function () {
        [$user, $workspace] = aclWorkspace();
        aclSetLevel($workspace, 'blocked');

        $this->withToken($user->test_token)->getJson('/api/scheduled-posts')
            ->assertStatus(403)->assertJsonPath('error', 'account_blocked');
        $this->withToken($user->test_token)->getJson('/api/billing/payments')->assertOk();
        $this->withToken($user->test_token)->getJson('/api/workspaces')->assertOk();
    });

    it('limited é só leitura: GET passa, escrita volta account_limited e billing segue liberado', function () {
        [$user, $workspace] = aclWorkspace();
        aclSetLevel($workspace, 'limited');

        $this->withToken($user->test_token)->getJson('/api/scheduled-posts')->assertOk();
        $this->withToken($user->test_token)->deleteJson('/api/scheduled-posts/'.fake()->uuid())
            ->assertStatus(403)->assertJsonPath('error', 'account_limited');
        $this->withToken($user->test_token)->getJson('/api/billing/payments')->assertOk();
        $this->withToken($user->test_token)->postJson('/api/billing/payments/'.fake()->uuid().'/pay')
            ->assertStatus(404);
    });

    it('grace e warning funcionam normalmente', function (string $level) {
        [$user, $workspace] = aclWorkspace();
        aclSetLevel($workspace, $level);

        $this->withToken($user->test_token)->getJson('/api/scheduled-posts')->assertOk();
    })->with(['grace', 'warning', 'full']);

    it('super admin ignora blocked e limited', function () {
        $admin = createSuperAdmin();
        aclSetLevel(Workspace::withoutGlobalScopes()->find($admin->currentAccess->workspace_id), 'blocked');

        $this->withToken($admin->test_token)->getJson('/api/scheduled-posts')->assertOk();
    });

    it('conta bloqueada não pode ser escolhida na troca de conta', function () {
        [$user] = aclWorkspace();
        $other = Workspace::withoutGlobalScopes()->create(['name' => 'Outra', 'is_personal_team' => false]);
        $role = Role::withoutGlobalScopes()->create(['name' => 'R', 'workspace_id' => $other->id]);
        Access::create(['user_id' => $user->id, 'role_id' => $role->id, 'workspace_id' => $other->id]);
        aclSetLevel($other, 'blocked');

        $this->withToken($user->test_token)->postJson("/api/workspaces/{$other->uuid}/switch")
            ->assertStatus(403)->assertJsonPath('error', 'account_blocked');

        expect(User::find($user->id)->access_id)->toBe($user->currentAccess->id);
    });

    it('a lista de contas marca a bloqueada', function () {
        [$user, $workspace] = aclWorkspace(['workspaces.view']);
        aclSetLevel($workspace, 'blocked');

        $this->withToken($user->test_token)->getJson('/api/workspaces')
            ->assertOk()
            ->assertJsonFragment(['blocked' => true]);
    });
});

describe('e-mails de cobrança', function () {
    function aclMails(string $subjectPart = ''): int
    {
        return Notification::sent(User::query()->get(), BillingAccessNotification::class)->count();
    }

    it('manda ao owner (quem fez o checkout) com o nome do workspace, uma vez por dia', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl', 'billing_user_id' => $user->id, 'name' => 'Agência Pandy'])->save();
        chgSubscribe($workspace, chgPrice());

        aclWebhook('invoice.payment_failed', 'evt_f', 'cus_acl');
        aclWebhook('invoice.payment_failed', 'evt_f2', 'cus_acl');
        app(AccessLevelService::class)->reevaluateAll();
        app(AccessLevelService::class)->reevaluateAll();

        Notification::assertSentToTimes($user, BillingAccessNotification::class, 1);
        Notification::assertSentTo($user, BillingAccessNotification::class, function ($n) use ($user) {
            $mail = $n->toMail($user);

            return $n->type->value === 'level_grace'
                && str_contains($mail->subject, 'Agência Pandy');
        });
    });

    it('cada nível novo manda o seu e-mail e o pagamento manda o de regularização', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl', 'billing_user_id' => $user->id])->save();
        chgSubscribe($workspace, chgPrice());
        $base = now()->startOfDay()->addHours(10);
        $this->travelTo($base);
        aclWebhook('invoice.payment_failed', 'evt_f', 'cus_acl');

        foreach ([3, 7, 14] as $days) {
            $this->travelTo($base->copy()->addDays($days)->addHour());
            app(AccessLevelService::class)->reevaluateAll();
        }
        aclWebhook('invoice.payment_succeeded', 'evt_p', 'cus_acl');

        $types = Notification::sent($user, BillingAccessNotification::class)->map(fn ($n) => $n->type->value)->all();

        expect($types)->toBe(['level_grace', 'level_warning', 'level_limited', 'level_blocked', 'access_restored']);
    });

    it('cancelamento manda o e-mail de encerramento', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['billing_user_id' => $user->id])->save();
        $sub = chgSubscribe($workspace, chgPrice());

        $sub->update(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()]);

        Notification::assertSentTo($user, BillingAccessNotification::class, fn ($n) => $n->type->value === 'subscription_closed');
        Notification::assertSentToTimes($user, BillingAccessNotification::class, 1);
    });

    it('sem billing_user_id o e-mail vai ao primeiro acesso do workspace', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['stripe_id' => 'cus_acl'])->save();
        chgSubscribe($workspace, chgPrice());

        aclWebhook('invoice.payment_failed', 'evt_f', 'cus_acl');

        Notification::assertSentTo($user, BillingAccessNotification::class);
    });

    it('avisa 5 dias antes da próxima cobrança, uma vez', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['billing_user_id' => $user->id])->save();
        chgSubscribe($workspace, chgPrice(), 'trialing', ['trial_ends_at' => now()->addDays(5)]);

        app(AccessLevelService::class)->reevaluateAll();
        app(AccessLevelService::class)->reevaluateAll();

        Notification::assertSentToTimes($user, BillingAccessNotification::class, 1);
        Notification::assertSentTo($user, BillingAccessNotification::class, fn ($n) => $n->type->value === 'renewal_notice');
    });

    it('não avisa fora da janela de 5 dias', function () {
        [$user, $workspace] = aclWorkspace();
        $workspace->forceFill(['billing_user_id' => $user->id])->save();
        chgSubscribe($workspace, chgPrice(), 'trialing', ['trial_ends_at' => now()->addDays(9)]);

        app(AccessLevelService::class)->reevaluateAll();

        Notification::assertNothingSent();
    });
});

describe('comando noturno', function () {
    it('billing:reevaluate roda e é agendado', function () {
        $this->artisan('billing:reevaluate')->assertSuccessful();

        $scheduled = collect(app(Schedule::class)->events())
            ->contains(fn ($e) => str_contains($e->command, 'billing:reevaluate'));
        expect($scheduled)->toBeTrue();
    });
});

describe('nível exibido ao front', function () {
    it('a assinatura mostra o nível real da régua', function () {
        [$user, $workspace] = aclWorkspace();
        chgSubscribe($workspace, chgPrice(), 'past_due');
        app(AccessLevelService::class)->markPastDue($workspace);

        $this->withToken($user->test_token)->getJson('/api/billing/subscription')
            ->assertOk()->assertJsonPath('data.access_level', 'grace');
    });
});
