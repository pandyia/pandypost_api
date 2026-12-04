# Spec 025 — Régua de inadimplência, bloqueio de conta e e-mails de cobrança

> Área crítica (billing + permissões/workspace). Status: **spec aprovada** pelo dono (questões em aberto respondidas, ver "Decisões" abaixo). Plan e tasks aprovados na mesma ordem ("faça tudo").
> **Reverte a decisão da spec 001 §7** ("dunning simplificado, sem `access_level`/`past_due_since`"): passa a existir uma régua de acesso persistida.
> Base: spec 001-billing, 004-confirmar-checkout, 024-mudanca-de-assinatura, 007 (central de notificações).

## Contexto

Hoje o acesso do tenant não depende da situação do pagamento: `EnsureSubscriptionAccess` existe mas **não está aplicado a nenhuma rota**, e `keepPastDueSubscriptionsActive()` mantém `past_due` como assinatura válida para sempre. O cliente em atraso nunca perde acesso, nem é avisado pela Pandypost (só há a notificação `payment_failed` na central e os e-mails do próprio Stripe).

O dono do produto definiu uma **régua de acesso** por tempo de inadimplência, com bloqueio, regularização por autoatendimento e e-mails próprios.

### Comportamento atual (spec reversa, lido no código)

- `Subscription` (subclasse do Cashier, por Workspace) **não tem colunas de dunning**. `billing_status` é derivado: `trialing` | `past_due` | `active` | `blocked` (este = não `valid()`). Nada é persistido.
- Webhook (`ProcessStripeWebhookJob`): `invoice.payment_failed` grava `Payment` como `failed` e notifica `PAYMENT_FAILED`; `invoice.payment_succeeded` grava `paid`; `invoice.voided` grava `void`; cancelamento notifica `SUBSCRIPTION_CANCELED` (no pedido e no fim). Idempotência por `event.id` (cache 1 dia). A sincronização da assinatura é do Cashier.
- Agendador (`routes/console.php`): não há tarefa de billing.
- `Plan` só tem os limites legados `monthly_posts_limit` e `social_accounts_limit`. **Não há módulos** nem terceiro limite.
- Autoatendimento existente: `PaymentMethodService` (setup intent, listar/adicionar/padrão/remover cartão) e checkout/troca de plano (spec 004/024). **Não existe** "pagar fatura em aberto".
- Seleção de conta: `User::resolveCurrentAccess()`, middleware `SetCurrentTenant`. Não há conceito de conta bloqueada.
- Notificações: `NotificationType` com família `billing` fixa (sempre e-mail + central); `NotificationService::notifyBilling` e `notifySubscriptionChanged`.
- **Não existe** contato de cobrança; "quem assinou" = owner do workspace (decisão do dono, abaixo).

## Escopo

1. **Estado de acesso persistido** na assinatura/workspace: nível, início da inadimplência, limites e módulos copiados do plano.
2. **Recálculo** a cada mudança da assinatura (criação, troca de preço, cancelamento, evento do gateway, pagamento) e **reavaliação noturna**.
3. **Régua** `full → grace → warning → limited → blocked`.
4. **Bloqueio** da conta (escolha de conta e rotas) e **modo só leitura** em `limited` (403 `account_limited`).
5. **Regularização** por autoatendimento (cartão + pagamento da fatura em aberto) e anulação pelo staff.
6. **E-mails próprios** de cobrança (quatro acontecimentos), com idempotência diária.

## Decisões de negócio já tomadas

1. **Destinatário dos e-mails:** o **owner do workspace** (quem assinou). Não há campo novo de contato de cobrança.
2. **Aviso de fim de assinatura vale para todas** as assinaturas (mensal e anual, em trial ou não).
3. **Idempotência dos e-mails:** chave = workspace + tipo de e-mail + dia. A mesma mudança repetida no mesmo dia (ex.: reavaliação rodada de novo) não reenvia.
4. **Escopo:** a régua inteira, não só os e-mails.

## Requisitos

### Nível de acesso e limites

- **RF-1.** Cada workspace tem um nível de acesso: `full`, `grace`, `warning`, `limited`, `blocked`. O nível, os limites do plano e os módulos ativos são **recopiados** a cada mudança da assinatura (criação, troca de preço, cancelamento, aviso do gateway, pagamento) e na reavaliação noturna.
- **RF-2.** Workspace **sem assinatura aberta**: `blocked`, limites zero, nenhum módulo. É o estado inicial de todo workspace.
- **RF-3.** Workspace **com assinatura aberta** recebe o nível calculado pela régua e os limites do plano.
- **RF-4.** **Trial:** conta em dia, nível `full`, mesmo sem cobrança iniciada.

### Inadimplência

- **RF-5.** A inadimplência começa quando uma fatura **falha ou vence** (assinatura vai a `past_due`) e grava `past_due_since`. Se já estava em curso, **mantém o início original**.
- **RF-6.** Cobrança que nunca começou: a inadimplência começa no **fim do trial**; sem trial, na **criação**.
- **RF-7.** Régua pelo tempo desde `past_due_since`:

| Situação | Nível |
|---|---|
| Em dia | `full` |
| Inadimplente há menos de 3 dias | `grace` |
| Inadimplente há 3 dias ou mais | `warning` |
| Inadimplente há 7 dias ou mais | `limited` |
| Inadimplente há 14 dias ou mais, ou assinatura cancelada | `blocked` |

- **RF-8.** Toda noite a reavaliação recalcula o nível de cada assinatura inadimplente e desce a conta na régua. Rodar de novo no mesmo dia não muda nada (idempotente).
- **RF-9.** **Só pagamento confirmado ou anulação encerra a inadimplência:** fatura paga (inclusive por autoatendimento) ou última fatura falhada **anulada pelo staff** (`invoice.voided`) apaga `past_due_since` e a conta volta a **`full`** (sem inadimplência em curso o nível calculado é `full`; ver Divergência 1 do tasks). O aviso do gateway de que a assinatura está `trialing`/`active` **não** apaga inadimplência em curso (ex.: Pix aparece `active` antes de a 1ª fatura ser paga).
- **RF-10.** Assinatura **cancelada** = `blocked`, limites zerados.

### Bloqueio e só leitura

- **RF-11.** Conta `blocked` aparece na escolha de conta **marcada como bloqueada** e **não pode ser escolhida**. Quem já estava nela tem **toda rota da conta recusada** (volta à escolha de conta). Rotas de regularização de billing (RF-13) e de escolha de conta continuam acessíveis.
- **RF-12.** Conta `limited`: **somente leitura.** Toda escrita na conta é recusada com **403 `account_limited`**; a leitura continua, inclusive faturas e histórico de pagamentos. As rotas de regularização (RF-13) são exceção.
- **RF-12a.** `grace` e `warning`: funcionamento normal. O resumo da conta devolve o nível para o front exibir o aviso em `warning`.

### Regularização

- **RF-13.** Em **qualquer nível** da régua, o admin do workspace (`billing.manage`) pode: cadastrar cartão e pagar a fatura em aberto pelo gateway. Pagamento confirmado → RF-9. Se o pagamento falhar ou exigir 3DS, responde erro de domínio pt-BR (padrão da spec 024), sem expor mensagem do Stripe.
- **RF-14.** A tela de escolha de conta mostra a conta bloqueada com a orientação "regularize pelo SaaS ou fale com o suporte" (contrato: campos no payload, texto é do front).

### E-mails de cobrança (owner do workspace)

Todos levam o **nome do workspace**, saem **após a confirmação (commit) da mudança** e respeitam a trava diária (decisão 3).

- **RF-15.** **5 dias antes do fim da assinatura:** avisa que a assinatura está prestes a expirar e que uma nova cobrança será feita em 5 dias.
- **RF-16.** **Conta entra em `grace`, `warning`, `limited` ou `blocked`:** informa o nível novo, o que ele restringe e, a partir de `limited`, que a regularização é com o suporte.
- **RF-17.** **Conta volta a `full` depois de uma regularização:** informa que o pagamento foi confirmado e o acesso voltou.
- **RF-18.** **Assinatura cancelada:** informa que a conta foi encerrada e como pedir os dados, por exportação feita pelo staff (conforme "Importação e Exportação de Dados").
- **RF-19.** Os e-mails são **adicionais** aos do Stripe e à notificação `payment_failed` já existente; não os substituem.

## Contrato de API (proposto, detalhar no plan)

- `GET /billing/subscription` e o resumo da conta passam a trazer `access_level` (e `past_due_since`, `blocked_reason` quando couber).
- Lista de contas/workspaces do usuário traz `access_level` e `blocked: bool`; selecionar conta bloqueada → erro de domínio (403 `account_blocked`).
- Rotas da conta bloqueada → 403 `account_blocked`; escrita em `limited` → 403 `account_limited`.
- Novo: pagar fatura em aberto (`POST /billing/invoices/{payment}/pay` ou similar), `billing.manage`.

## Critérios de aceite

1. Workspace novo sem assinatura: `blocked`, limites 0.
2. Fatura falha com assinatura em dia: `past_due_since = agora`, nível `grace`; falhar de novo não muda `past_due_since`.
3. Reavaliação com `past_due_since` há 3d / 7d / 14d: `warning` / `limited` / `blocked`; rodar duas vezes seguidas dá o mesmo resultado e **um único e-mail** por nível/dia.
4. Trial sem cobrança iniciada: `full`; passado o fim do trial sem pagamento: inadimplência começa no fim do trial.
5. Evento `customer.subscription.updated` com status `active` **não** zera `past_due_since` em curso (caso Pix).
6. Fatura paga (webhook ou autoatendimento) e fatura falhada anulada: `past_due_since = null`, nível `grace`, e-mail de regularização.
7. Cancelamento: `blocked`, limites 0, e-mail de encerramento.
8. `blocked`: escolha da conta recusada; rotas da conta 403; rotas de regularização funcionam.
9. `limited`: `POST/PUT/PATCH/DELETE` na conta → 403 `account_limited`; `GET` ok, inclusive faturas e pagamentos.
10. E-mails: nome do workspace, destinatário = owner, enviados só após o commit, sem reenvio no mesmo dia.
11. E-mail de 5 dias antes: enviado uma vez por ciclo, para mensal e anual.
12. Todas as rotas novas: happy path, validação, **403** e **isolamento entre workspaces** (404 e nada muda no banco).

## Fora de escopo

- Exportação/importação de dados pelo staff (só é citada no texto do e-mail de cancelamento).
- Telas do front (banner de `warning`, tela de escolha de conta).
- Mudar a política de retentativas do Stripe.
- Produtos/preços do Stripe.

## Decisões sobre as questões em aberto (respondidas pelo dono)

1. **RF-15 "fim da assinatura"** = data da **próxima cobrança** (`nextBillingAt`). Assinatura com cancelamento agendado não tem próxima cobrança e não recebe este aviso.
2. **Limites e módulos:** feito "do jeito profissional": o workspace guarda uma **cópia** (`access_limits`, `access_modules`) do plano, recopiada a cada recálculo. Hoje o `Plan` só tem `monthly_posts_limit` e `social_accounts_limit`; módulos e o terceiro limite entram na cópia quando o `Plan` os tiver (a estrutura é um JSON extensível, sem migration nova).
3. **Fim do trial e Pix:** valida-se no Stripe (já em uso). Até lá a regra segue o texto: só pagamento confirmado ou anulação encerra a inadimplência.
4. **Owner = quem fez o checkout** (`workspaces.billing_user_id`, gravado no início do checkout). Quem assina não sai do workspace; cancelou, encerra tudo. Fallback: o primeiro acesso do workspace.
5. **Super admin** ignora `blocked` e `limited`.
6. **Contas existentes:** migration de backfill (assinatura válida → `full`; sem assinatura → `blocked`) e **régua sempre ativa** (decisão do dono, 2026-12-04: sem feature flag). Antes de publicar em produção, rodar as migrations e `make billing-reevaluate` e conferir os níveis.
7. **Posts já agendados:** a esteira de publicação **não muda** nesta spec (área crítica própria). Quem está em `limited`/`blocked` não agenda nem edita nada novo; o que já estava agendado segue saindo. Pausar a esteira em `blocked` fica como apontamento para spec futura.
8. **RF-16** também sai ao entrar em `grace` (junto do `payment_failed` existente).
