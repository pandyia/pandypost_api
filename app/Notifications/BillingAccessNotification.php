<?php

namespace App\Notifications;

use App\Enums\BillingMailType;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail de cobrança próprio (spec 025). Só e-mail: não entra na central.
 */
class BillingAccessNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public BillingMailType $type,
        public string $workspaceName,
        public array $data = [],
    ) {
        $this->afterCommit = true;
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        [$subject, $lines] = $this->content();

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.billing-access', [
                'user' => $notifiable,
                'workspaceName' => $this->workspaceName,
                'subject' => $subject,
                'lines' => $lines,
                'billingUrl' => rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/').'/settings/billing',
            ]);
    }

    /** @return array{0: string, 1: array<int, string>} */
    private function content(): array
    {
        $ws = $this->workspaceName;

        return match ($this->type) {
            BillingMailType::RENEWAL_NOTICE => [
                "A assinatura de {$ws} renova em 5 dias",
                ["A assinatura do workspace {$ws} está prestes a expirar e uma nova cobrança será realizada em 5 dias.", 'Confira o cartão cadastrado para evitar pendências.'],
            ],
            BillingMailType::LEVEL_GRACE => [
                "Pagamento pendente em {$ws}",
                ["Não conseguimos confirmar o pagamento do workspace {$ws}. Sua conta segue funcionando normalmente, em período de carência.", 'Regularize o pagamento pelo sistema para evitar restrições.'],
            ],
            BillingMailType::LEVEL_WARNING => [
                "Atenção: pagamento em atraso em {$ws}",
                ["O pagamento do workspace {$ws} continua em atraso. A conta segue funcionando, mas passará a ter restrições se a pendência não for resolvida.", 'Regularize o pagamento pelo sistema.'],
            ],
            BillingMailType::LEVEL_LIMITED => [
                "{$ws} está em modo somente leitura",
                ["Por causa do atraso no pagamento, o workspace {$ws} passou para o modo somente leitura: você pode consultar tudo, inclusive faturas, mas não pode criar nem alterar nada.", 'A regularização é feita pelo sistema ou com o suporte.'],
            ],
            BillingMailType::LEVEL_BLOCKED => [
                "{$ws} foi bloqueado",
                ["Por causa do atraso no pagamento, o workspace {$ws} foi bloqueado e não pode ser acessado.", 'Para regularizar, fale com o suporte.'],
            ],
            BillingMailType::ACCESS_RESTORED => [
                "Pagamento confirmado em {$ws}",
                ["O pagamento do workspace {$ws} foi confirmado e o acesso à conta voltou ao normal."],
            ],
            BillingMailType::SUBSCRIPTION_CLOSED => [
                "A conta {$ws} foi encerrada",
                ["A assinatura do workspace {$ws} foi cancelada e a conta foi encerrada.", 'Para pedir os seus dados, fale com o suporte: a exportação é feita pela nossa equipe, conforme a política de Importação e Exportação de Dados.'],
            ],
        };
    }
}
