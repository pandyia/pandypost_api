<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Stripe\Exception\CardException;
use Stripe\StripeObject;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Notification::fake();
});

/** Workspace inadimplente com fatura falhada e cartão padrão no Stripe falso. */
function payScenario(array $permissions = ['billing.view', 'billing.manage'], bool $withCard = true): array
{
    $user = createUserWithPermissions($permissions);
    $workspace = Workspace::withoutGlobalScopes()->find($user->currentAccess->workspace_id);
    $workspace->forceFill(['stripe_id' => 'cus_pay_1'])->save();
    chgSubscribe($workspace, $price = chgPrice(), 'past_due');
    $fake = chgFakeStripe($price);

    $fake->respond('customers.retrieve', StripeObject::constructFrom([
        'id' => 'cus_pay_1',
        'invoice_settings' => ['default_payment_method' => $withCard
            ? ['id' => 'pm_1', 'object' => 'payment_method', 'customer' => 'cus_pay_1', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]
            : null],
    ]));

    $payment = Payment::create([
        'workspace_id' => $workspace->id,
        'status' => 'failed',
        'amount' => 4990,
        'currency' => 'brl',
        'gateway_invoice_id' => 'in_pay_1',
        'gateway_hosted_invoice_url' => 'https://invoice.stripe.test/i/1',
    ]);

    return [$user, $workspace, $payment, $fake];
}

describe('pagar fatura em aberto', function () {
    it('paga no cartão padrão, encerra a inadimplência e devolve a conta a full', function () {
        [$user, $workspace, $payment, $fake] = payScenario();
        $fake->respond('invoices.pay', StripeObject::constructFrom(['id' => 'in_pay_1', 'status' => 'paid']));
        expect(Workspace::allAccess()->find($workspace->id)->access_level)->toBe('grace');

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'paid');

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('full')
            ->and($fresh->past_due_since)->toBeNull()
            ->and($payment->refresh()->status)->toBe(PaymentStatus::PAID)
            ->and($fake->callsTo('invoices.pay')[0][1])->toBe(['payment_method' => 'pm_1']);
    });

    it('funciona com a conta bloqueada pela régua', function () {
        [$user, $workspace, $payment, $fake] = payScenario();
        Workspace::allAccess()->whereKey($workspace->id)->update(['access_level' => 'blocked']);
        $fake->respond('invoices.pay', StripeObject::constructFrom(['status' => 'paid']));

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")->assertOk();
    });

    it('cartão recusado vira invoice_payment_failed e nada muda', function () {
        [$user, $workspace, $payment, $fake] = payScenario();
        $fake->respond('invoices.pay', CardException::factory('Your card was declined.', 402, null, null, null, null, 'card_declined'));

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")
            ->assertStatus(402)
            ->assertJsonPath('error', 'invoice_payment_failed');

        expect($payment->refresh()->status)->toBe(PaymentStatus::FAILED)
            ->and(Workspace::allAccess()->find($workspace->id)->past_due_since)->not->toBeNull();
    });

    it('sem cartão padrão responde no_payment_method', function () {
        [$user, , $payment] = payScenario(withCard: false);

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")
            ->assertStatus(422)->assertJsonPath('error', 'no_payment_method');
    });

    it('fatura já paga não é cobrada de novo', function () {
        [$user, , $payment, $fake] = payScenario();
        $payment->update(['status' => 'paid']);

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")
            ->assertStatus(409)->assertJsonPath('error', 'invoice_not_payable');

        expect($fake->called('invoices.pay'))->toBeFalse();
    });

    it('exige billing.manage (403)', function () {
        [$user, , $payment, $fake] = payScenario(['billing.view']);

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$payment->uuid}/pay")->assertStatus(403);

        expect($fake->called('invoices.pay'))->toBeFalse();
    });

    it('fatura de outro workspace é 404 e nada muda', function () {
        [$user, , , $fake] = payScenario();
        $other = Workspace::withoutGlobalScopes()->create(['name' => 'Outro', 'is_personal_team' => false]);
        $foreign = Payment::create([
            'workspace_id' => $other->id, 'status' => 'failed', 'amount' => 1, 'currency' => 'brl', 'gateway_invoice_id' => 'in_foreign',
        ]);

        $this->withToken($user->test_token)->postJson("/api/billing/payments/{$foreign->uuid}/pay")->assertStatus(404);

        expect($fake->called('invoices.pay'))->toBeFalse()
            ->and($foreign->refresh()->status)->toBe(PaymentStatus::FAILED);
    });
});
