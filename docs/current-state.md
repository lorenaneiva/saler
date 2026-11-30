# Estado atual do projeto

Revisão documental do código, testes, migrations, requisitos e histórico Git até 26/11/2026. “Implementado” abaixo significa que existe fluxo de código e cobertura relacionada; não representa homologação em produção ou validação manual completa de todos os navegadores.

## Implementado com cobertura identificada

- Login/logout por sessão, proteção de rotas e bloqueio após cinco tentativas de login inválidas (`AuthenticationTest`).
- Segurança (27/11/2026): cargos Root/Administrador, módulo Segurança › Usuários exclusivo do Root (listagem com busca, filtros e ordenação; cadastro em drawer; edição na linha; desativação/reativação; redefinição de senha), troca da própria senha, troca obrigatória de senha temporária, bloqueio de inativas, revogação de sessões, último acesso e `app:create-user --role` com Root único (`SecurityUsersTest`, `PasswordChangeTest`, `CargoMigrationTest`, `CreateUserCommandTest`). Matriz em [regras de negócio](business-rules.md#segurança-cargos-e-acesso-implementado-em-27112026).
- Cadastros de categoria, produto, cliente e fornecedor; busca/paginação; desativação de produtos, fornecedores e categorias já usadas (categoria só sem produtos ativos); reativação de fornecedor e categoria; filtro de situação em categorias (ativas por padrão); edição contextual de categoria/fornecedor/cliente e drawer de produto (`CategoryTest`, `ProductTest`, `CustomerTest`, `SupplierTest`, `InlineEditingTest`, `ProductDrawerTest`). `CustomerTest` cobre acesso de visitante, criação/listagem/consulta, edição, validação, resumo financeiro e histórico de compras exibido por padrão ao abrir o perfil (aba Compras).
- Compra com múltiplos itens, cadastro de produto pela compra, desconto, atualização imediata de estoque/custo médio e cancelamento com reversão condicionada a saldo (`PurchaseTest`). Há estados pending/confirmed/cancelled, embora o fluxo de criação confirme imediatamente.
- Consulta de estoque, histórico de movimentos, motivos e entradas/saídas manuais com auditoria (`StockTest`).
- Venda com múltiplos itens, snapshots de preço/custo, desconto, baixa de estoque e rejeição atômica por saldo insuficiente (`SaleTest`).
- Pagamentos de cliente com métodos definidos, alocação automática priorizando a quitação das compras com menor saldo (com prévia da distribuição no drawer), pagamento direto por venda, saldo em aberto, idempotência da submissão e rejeição de excesso (`CustomerPaymentTest`). Perfil apresenta compra/pagamento e resumo financeiro.
- Parcelamento (30/11/2026): venda parcelada com entrada opcional e prévia das parcelas; seção Parcelas na venda com pagamento por parcela; perfil com situação das contas (vencido, vence hoje, não parceladas, a vencer, próximo vencimento) e aba Parcelas; distribuição automática por vencimento com antecipação confirmada e distribuição manual (`SaleInstallmentTest`, `InstallmentPaymentTest`).
- Combobox/autocomplete global com busca local/assíncrona; drawer de produto reaproveita formulário; busca nas listagens (`AutocompleteTest`, `ListSearchTest`).
- Componente comum de moeda com saída de duas casas brasileiras (`MoneyFormattingTest`) e cálculos JS de preço/margem cobertos por testes unitários.

## Parcial ou não implementado perante o requisito

- Cancelamento de venda com preservação do histórico e estorno/devolução não tem rota/Action.
- Estorno de pagamentos, juros/multa/renegociação e lista dedicada de clientes devedores não estão implementados.
- Relatórios RF018–RF023 e cobrança via WhatsApp RF024 são evoluções futuras no PDF, sem telas/rotas correspondentes identificadas.
- Produto guarda um fornecedor direto opcional; a compra preserva seu fornecedor. Não há relação produto-fornecedores múltipla como cadastro de fornecimento.
- Requisito diz permitir cancelar compra sem entrada; o caminho da compra criada hoje confirma de imediato, embora exista estado pending e rota para cancelar/confirmar.
- A busca assíncrona de autocomplete tem um conjunto de fontes whitelist e precisa ser mantida alinhada a cada nova relação; não equivale a carregamento remoto universal para todo select.

## Bugs conhecidos e dívidas técnicas observáveis

- `tests/Feature/CustomerTest.php` foi sobrescrito por engano com conteúdo Blade no commit `025bb3e` e restaurado em 26/11/2026 a partir da versão anterior.
- Corrigido em 26/11/2026: `<x-ui.money>` exibia `R$ 0,00` quando recebia `BigDecimal` (ex.: `Sale::paidAmount()`/`outstandingAmount()`), afetando “Valor pago”/“Saldo em aberto” no detalhe da venda e as colunas Pago/Em aberto do perfil do cliente. O componente agora aceita qualquer `Stringable`; cobertura em `MoneyFormattingTest` e `ListSearchTest`. A seção padrão antiga `resumo` (que consultava listas sem exibi-las) foi removida.
- `tests/Feature/ExampleTest.php` e `tests/Unit/ExampleTest.php` são testes de scaffold, não evidência de requisito de domínio.
- `README.md` original era o README padrão do Laravel (substituído por overview e instruções neste trabalho); o nome/descrição Composer ainda identificam o esqueleto `laravel/laravel`.
- A modelagem lógica original (imagem removida do repositório em 26/11/2026) não tinha situação em categoria; `is_active` e `has_had_products` foram adicionados em 26/11/2026 (migration `add_status_columns_to_categories_table`).
- O PDF é documento de referência original, não especificação executável; algumas regras planejadas divergem do código, listadas em [regras de negócio](business-rules.md).
- `ConfirmPurchase` arredonda custo médio a 4 casas; `CancelPurchase` retira quantidade, mas não recalcula custo médio. Definir política antes de mexer, considerando vendas/entradas subsequentes e auditabilidade.
- A exibição monetária em `<x-ui.money>` converte para float antes de `number_format`; embora testes cubram valores usuais e a camada seja somente apresentação, vale avaliar limites de precisão para valores extremos permitidos pelas colunas.
- Testes cobrem controllers/HTML/ações e utilitários, mas não foi identificado teste automatizado real de navegador para foco, leitor de tela, posicionamento/responsividade do drawer e autocomplete. Acessibilidade visual precisa de verificação manual.

Em 26/11/2026 a suíte PHPUnit completa (90 testes) e os testes JS de `tests/Unit/*.test.js` (8 testes) foram executados e aprovados. Não há bug de interface assumido sem evidência; itens acima são lacunas ou riscos a validar.

- Fuso horário (30/11/2026): `app.timezone` é `America/Belem` (fixo no config, não por variável de ambiente). “Hoje” das validações, vencimentos e situações das parcelas segue o horário local. A migration `convert_timestamps_to_local_timezone` reescreveu os timestamps gravados em UTC como horário de Belém, mantendo o mesmo instante (`LocalTimezoneTest`). `failed_jobs.failed_at` continua no relógio do banco (UTC).
- Segurança: não há auditoria de quem confirmou/cancelou compras, editou preços/cadastros ou executou ações de Segurança (proposta em [regras de negócio](business-rules.md#histórico-de-operações-e-proposta-de-auditoria-planejado-não-implementado)). Não há recuperação de senha por e-mail: se a conta Root perder a senha, a recuperação exige acesso ao banco (ex.: rodar `app:create-user` não resolve, pois o Root já existe). A revogação imediata de sessões depende do driver `database` (usado em desenvolvimento e no Render); em outros drivers a sessão cai na requisição seguinte.

## Próximos passos recomendados

1. Definir com o negócio a política de custo médio após estorno de compra confirmada.
2. Priorizar e especificar vencimentos/parcelamento, cancelamento/estorno e relatórios antes de implementar tabelas e fluxos novos.
3. Adicionar cobertura de navegador para fluxos críticos de drawer/autocomplete e acessibilidade.
4. Rever precisão de apresentação em limites extremos e documentar versões/ambientes de produção quando existirem dados confiáveis.
