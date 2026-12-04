# Plan 025 — Régua de inadimplência

> Área crítica. Ver `spec.md`. Sem Repository/Actions: Service com Eloquent direto.

## 1. Decisões (e alternativa descartada)

- **Estado persistido no `workspaces`** (`access_level`, `past_due_since`, `access_limits`, `access_modules`, `billing_user_id`), não na `subscriptions`. Motivo: o nível vale para a conta mesmo sem assinatura (RF-2) e a escolha de conta já lê workspaces. *Descartado:* colunas na `subscriptions` (workspace sem assinatura ficaria sem lugar para o estado).
- **Um único ponto de cálculo: `AccessLevelService::sync()`**, chamado por todos os gatilhos (webhooks, confirmação de checkout, troca de plano, pagamento, comando noturno). Idempotente.
- **Inadimplência só termina por pagamento/anulação** (RF-9): `sync` nunca zera `past_due_since` por status do Stripe.
- **Início de `past_due_since`:** o evento `invoice.payment_failed` grava o instante do evento; se `sync` vê `past_due`/`unpaid` sem início, usa `trial_ends_at` (se passou) ou `created_at` da assinatura quando nunca houve pagamento, senão `now()` (RF-5/RF-6).
- **Cancelada** (`ended()` ou `canceled`/`incomplete_expired`): `blocked`, limites 0. Cancelamento agendado ainda dentro do período pago segue a régua normal.
- **Sem feature flag:** a régua é sempre ativa (decisão do dono). Existiu uma flag `billing.access.enforce` no início; foi removida. Risco aceito: contas sem assinatura ou com backfill errado ficam bloqueadas assim que o código sobe; mitigação é migrar e rodar `billing:reevaluate` antes de publicar. Nos testes, o `TestCase` cria o workspace como `full`.
- **Enforcement por middleware** `access.level` no grupo autenticado+verificado. Isentas (conta ainda precisa operar): `billing/*`, `notifications*`, `notification-preferences`, `me/*`, `workspaces` (listar/criar/ver), `workspaces/*/switch`. Em `blocked` recusa tudo o resto (403 `account_blocked`); em `limited` recusa não-GET (403 `account_limited`). Super admin passa. *Descartado:* checar por controller (esquecimento garantido).
- **E-mail** = `Notification` só `mail`, na fila, com `afterCommit`; trava de duplicidade na tabela `billing_mail_logs` com índice único (workspace, tipo, dia) via `insertOrIgnore`; o claim e o envio rodam em `DB::afterCommit`. *Descartado:* trava em cache (some no flush e não é auditável).
- **Autoatendimento:** `POST /billing/payments/{payment}/pay` paga a fatura em aberto no cartão padrão (`invoices->pay`), reutiliza o mapeamento de erro 3DS/recusa da spec 024. Cartão: rotas existentes.

## 2. Modelo de dados

- Migration A: `workspaces` + `access_level` (string, default `blocked`, índice), `past_due_since` (timestamp null), `access_limits` (json null), `access_modules` (json null), `billing_user_id` (FK users null, nullOnDelete).
- Migration B: `billing_mail_logs` (`id`, `workspace_id` FK cascade, `type`, `sent_on` date, timestamps; único `workspace_id+type+sent_on`).
- Migration C (dados): backfill — workspace com assinatura `active|trialing|past_due` não encerrada → `full`; demais ficam `blocked`. O comando `billing:reevaluate` completa limites e inadimplência depois do deploy.
- SQLite/PostgreSQL compatíveis (json/string/date).

## 3. Arquivos

- `config/billing.php` (flag, dias da régua, aviso de renovação).
- `app/Enums/AccessLevel.php`; `app/Enums/BillingMailType.php`.
- `app/Enums/Exceptions/AccountAccessError.php` + `app/Exceptions/AccountAccessException.php`.
- `app/Services/Billing/AccessLevelService.php` (sync, markPastDue, clearPastDue, reevaluateAll, renewalNotices).
- `app/Services/Billing/BillingMailService.php` (destinatário, trava diária, envio afterCommit).
- `app/Notifications/BillingAccessNotification.php` + `resources/views/emails/billing-access.blade.php`.
- `app/Http/Middleware/EnforceAccessLevel.php` (alias `access.level`, `bootstrap/app.php`), rotas.
- `app/Console/Commands/ReevaluateAccessLevelsCommand.php` + `routes/console.php` (diário 00:30).
- `app/Services/Billing/Tenant/InvoicePaymentService.php`; `PaymentController::pay`; `BillingError` (+4 códigos).
- Alterados: `ProcessStripeWebhookJob` (sync nos eventos de fatura), listener `WebhookHandled` para eventos de assinatura, `HandleStripeWebhook::HANDLED` (+`customer.subscription.created`), `CheckoutService::start` (grava `billing_user_id`), `ConfirmCheckoutService`, `ChangeSubscriptionService` (sync ao final), `WorkspaceService::switchWorkspace` (recusa bloqueada), `Workspace` (`$hidden`, `$appends blocked`), `SubscriptionResource` e `MeResource`/`SwitchWorkspaceResource` (nível).

## 4. Efeitos colaterais

Webhooks passam a gravar nível; e-mails só com a flag ligada; auditoria: `Workspace` já é `Auditable` (mudança de nível aparece nos logs). Nenhuma chamada nova ao Stripe, exceto o `pay` e `nextBillingAt` (já cacheado) no aviso noturno.

## 5. Testes (Pest, `tests/Feature/Billing/AccessLevel*`, `tests/Feature/Security/`)

Unitário da régua (dias → nível), sync (cada critério de aceite), webhook (failed/paid/void/Pix `active`), middleware (blocked/limited/super admin/isentas/flag), troca de conta bloqueada, `pay` (sucesso, recusa, 3DS, 403, isolamento), e-mails (destinatário, nome do workspace, afterCommit, trava diária, reavaliação repetida, aviso de 5 dias), segurança (nada de tenant vem do request).

## 6. Riscos

1. **Pix/`incomplete` sem validar** — regra segue o texto; validar no Stripe e registrar em Divergências.
2. **Backfill errado bloqueia cliente pagante** — mitigado pela flag desligada por padrão e pelo comando de reavaliação antes de ligar.
3. **Race webhook × Cashier** — eventos de assinatura sincronizam no `WebhookHandled` (depois do Cashier); os de fatura, no job depois do upsert do `Payment`.
4. **Esteira de publicação não pausa em `blocked`** (decisão 7).
