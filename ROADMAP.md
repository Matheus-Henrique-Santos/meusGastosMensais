# Roadmap — Meus Gastos

Cada item é entregue com testes, CI verde e critérios de aceite definidos antes do código.

- [x] 1. Scaffold: Laravel 13 + Livewire, PostgreSQL, Pest/Pint/Larastan, CI, autenticação própria, README e ROADMAP
- [x] 2. Contas (corrente, poupança, carteira, cartão) e categorias hierárquicas por usuário
- [x] 3. Lançamentos: receitas, despesas e transferências em centavos; saldo derivado; lista mensal
- [x] 4. Importação de extrato OFX/CSV com prévia e deduplicação
- [x] 5. Regras de categorização automática
- [x] 6. Cartão de crédito: faturas, compras parceladas e pagamento de fatura
- [x] 7. Orçamento mensal por categoria com alertas em 80% e 100%
- [ ] 8. Recorrências (contas fixas) geradas por agendamento idempotente
- [ ] 9. Conector de agregação bancária (contrato, driver fake, webhook assinado com HMAC, sincronização em fila)
- [ ] 10. Painel: fluxo de caixa, gastos por categoria e evolução do saldo
- [ ] 11. Metas de economia
- [ ] 12. Compartilhamento familiar com papéis
- [ ] 13. API REST v1 (Sanctum) documentada em OpenAPI
- [ ] 14. Docker Compose e README final
