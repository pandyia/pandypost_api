<?php

namespace App\Services\Billing\Tenant;

use App\Enums\PaymentStatus;
use App\Exceptions\BillingException;
use App\Models\Payment;
use App\Models\Workspace;
use App\Services\BaseService;
use App\Services\Billing\AccessLevelService;
use Laravel\Cashier\Cashier;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;

/**
 * Histórico de pagamentos/faturas do cliente, a partir da tabela Payment local
 * (populada pelo webhook). Escopado ao workspace via BelongsToWorkspace.
 */
class PaymentService extends BaseService
{
    protected array $orderBy = ['created_at' => 'desc'];

    protected array $normalFilter = ['status'];

    public function __construct(Payment $payment, private readonly AccessLevelService $access)
    {
        parent::__construct($payment);
    }

    /**
     * Paga a fatura em aberto no cartão padrão (autoatendimento, spec 025 RF-13). Pagamento confirmado
     * encerra a inadimplência. Erros do gateway viram erro de domínio em pt-BR, sem a mensagem do Stripe.
     */
    public function pay(Workspace $workspace, string $paymentUuid): Payment
    {
        // Escopado ao workspace corrente: fatura de outro workspace é 404.
        $payment = Payment::where('uuid', $paymentUuid)->firstOrFail();

        if (! $payment->gateway_invoice_id || ! in_array($payment->status, [PaymentStatus::FAILED, PaymentStatus::PENDING], true)) {
            throw BillingException::invoiceNotPayable();
        }

        $method = $workspace->hasStripeId() ? $workspace->defaultPaymentMethod() : null;

        if (! $method) {
            throw BillingException::noPaymentMethod();
        }

        try {
            $invoice = Cashier::stripe()->invoices->pay($payment->gateway_invoice_id, ['payment_method' => $method->id]);
        } catch (CardException $e) {
            report($e);

            throw BillingException::invoicePaymentFailed();
        } catch (ApiErrorException $e) {
            report($e);

            if ($e->getStripeCode() === 'invoice_payment_intent_requires_action') {
                throw BillingException::invoiceActionRequired($payment->gateway_hosted_invoice_url);
            }

            throw BillingException::gatewayError();
        }

        if (($invoice->status ?? null) !== 'paid') {
            throw BillingException::invoicePaymentFailed();
        }

        $payment->forceFill(['status' => PaymentStatus::PAID, 'paid_at' => now()])->save();

        $this->access->clearPastDue($workspace);
        $this->access->sync($workspace, 'invoice_paid');

        return $payment->refresh();
    }
}
