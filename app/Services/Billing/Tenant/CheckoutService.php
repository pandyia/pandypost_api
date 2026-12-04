<?php

namespace App\Services\Billing\Tenant;

use App\Exceptions\BillingException;
use App\Models\Price;
use App\Models\Workspace;

/**
 * Inicia a assinatura via Stripe Checkout (Cashier). O estado real da
 * assinatura é sincronizado depois pelos webhooks (fase 2).
 */
class CheckoutService
{
    /**
     * Cria a Checkout Session (mode=subscription) e retorna a URL hospedada.
     *
     * Regra: uma assinatura ativa por workspace.
     */
    public function start(Workspace $workspace, string $priceUuid, ?int $userId = null): string
    {
        // A resolução vem antes das regras: preço inexistente responde 404, como sempre foi.
        $price = Price::where('uuid', $priceUuid)->firstOrFail();

        if ($workspace->subscribed('default')) {
            throw BillingException::alreadySubscribed();
        }

        if (! $price->gateway_price_id) {
            throw BillingException::priceNotSynced();
        }

        // Quem inicia o checkout é o responsável pela cobrança: destinatário dos e-mails (spec 025).
        if ($userId) {
            Workspace::allAccess()->whereKey($workspace->id)->update(['billing_user_id' => $userId]);
        }

        $builder = $workspace->newSubscription('default', $price->gateway_price_id);

        if ($price->trial_period_days > 0) {
            $builder->trialDays($price->trial_period_days);
        }

        $checkout = $builder
            ->withMetadata([
                'workspace_uuid' => $workspace->uuid,
                'price_uuid' => $price->uuid,
            ])
            ->checkout([
                'success_url' => config('services.stripe.checkout_success_url').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => config('services.stripe.checkout_cancel_url'),
            ]);

        return $checkout->url;
    }
}
