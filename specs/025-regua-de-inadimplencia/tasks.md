# Tasks 025 — Régua de inadimplência

- [x] 1. `config/billing.php`, enums `AccessLevel`/`BillingMailType`, `AccountAccess*` — teste: régua por dias (limites 2/3/6/7/13/14)
- [x] 2. Migrations A, B, C + model `BillingMailLog` + `Workspace` ($hidden, `blocked`) — teste: roda em SQLite; defaults
- [x] 3. `AccessLevelService` (sync/markPastDue/clearPastDue) — teste: critérios 1, 2, 4, 5, 6, 7
- [x] 4. `BillingMailService` + notification + view — teste: critério 10 (owner, nome, afterCommit, trava diária)
- [x] 5. Gatilhos: webhook de fatura, `WebhookHandled`, checkout, confirmação, troca — teste: critérios 2, 5, 6
- [x] 6. Comando `billing:reevaluate` + agenda + aviso de 5 dias — teste: critérios 3, 11
- [x] 7. Middleware `access.level`, rotas, switch de conta — teste: critérios 8, 9 + super admin + flag
- [x] 8. `pay` (service, controller, rota, erros) — teste: sucesso, recusa, 3DS, 403, isolamento
- [x] 9. Resources (nível em subscription/me/switch) — teste: contrato
- [x] 10. Teste de segurança em `tests/Feature/Security/`
- [ ] 11. Scribe (`make docs`), Pint `--dirty` (feito), suíte inteira (feito: 1451 passando)

## Divergências

1. **RF-9 "volta a `grace`" × e-mail "volta a `full`":** sem inadimplência em curso a régua dá `full`; implementado `full` (coerente com a tabela e com o e-mail). Se o dono quiser `grace` por algum tempo após regularizar, é regra nova.
2. **Gatilho de assinatura:** em vez de listener de webhook, o recálculo roda no evento `saved` do model `Subscription` (cobre Cashier, confirmação de checkout e troca de plano de uma vez).
3. **Aviso de renovação** não vai para assinatura com cancelamento agendado (não há próxima cobrança).
4. **Bug achado nos testes e corrigido:** após pagar, o status `past_due` local ainda defasado reiniciava a inadimplência; agora só reinicia com fatura em aberto ou cobrança nunca paga.
5. **Não validado:** PostgreSQL (migrations só rodadas em SQLite), Stripe real (Pix/`incomplete`, `invoices.pay`) e o texto/visual dos e-mails em cliente de e-mail.
6. **Régua sempre ativa (sem flag):** antes de publicar em produção, rodar as migrations e `make billing-reevaluate` e conferir os níveis.
7. **Esteira de publicação** não pausa em `blocked` (decisão 7 da spec): apontamento para spec futura.
