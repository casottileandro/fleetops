# Alterações do projeto de corridas

## Em desenvolvimento — 6 de dezembro de 2026

- Adicionada a estrutura de dados para propostas de tarifa criadas pelo motorista, tanto para corridas iniciadas por ele quanto para solicitações do passageiro.
- A proposta guarda valor em centavos, taxa do passageiro e total separados, partes envolvidas, origem, destino, prazo de validade, versão e chave de idempotência.
- Criadas regras de domínio para validar valor positivo dentro do limite da empresa e restringir aceite/recusa ao passageiro, revogação ao motorista e decisões após expiração; adicionados testes unitários dessas regras.
- Adicionadas duas rotas de consulta somente leitura de propostas pendentes e válidas para o passageiro autenticado, limitadas à sua empresa e conta, sem expor dados internos ou aceitar preço.
- A tabela e as rotas não criam ordem, transação ou cobrança. Faltam criação de proposta, transições atômicas, aceite do passageiro, integração dos aplicativos e pagamento.

## Verificação — 7 de dezembro de 2026

- Actions habilitadas pelo proprietário no fork FleetOps. Uma nova alteração no PR aciona o PHP CI para conferir dependências, lint e testes.
- A migração ainda precisa ser exercitada em banco de teste antes de qualquer implantação; não foi aplicada em produção.
