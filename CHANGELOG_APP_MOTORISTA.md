# Alterações do projeto de corridas

## Em desenvolvimento — 6 de dezembro de 2026

- Adicionada a estrutura de dados para propostas de tarifa criadas pelo motorista, tanto para corridas iniciadas por ele quanto para solicitações do passageiro.
- A proposta guarda valor em centavos, taxa do passageiro e total separados, partes envolvidas, origem, destino, prazo de validade, versão e chave de idempotência.
- Criadas regras de domínio para validar valor positivo dentro do limite da empresa e restringir aceite/recusa ao passageiro, revogação ao motorista e decisões após expiração; adicionados testes unitários dessas regras.
- Adicionadas duas rotas de consulta somente leitura de propostas pendentes e válidas para o passageiro autenticado, limitadas à sua empresa e conta, sem expor dados internos ou aceitar preço.
- A tabela e as rotas não criam ordem, transação ou cobrança. Faltam criação de proposta, transições atômicas, aceite do passageiro, integração dos aplicativos e pagamento.

## Verificação — 7 de dezembro de 2026

- Actions habilitadas pelo proprietário no fork FleetOps. O PHP CI do repositório foi executado, mas a instalação de dependências falhou: `fleetbase/core-api` exige a cadeia `laravel-notification-channels/apn` → `edamov/pushok` → `web-token/jwt-library ^3.0`, cujas versões encontradas foram bloqueadas por avisos de segurança do Composer. A proteção não foi desativada; lint e testes completos não foram executados.
- Adicionado workflow isolado de PHP 8.2 com dependências de teste próprias, sem mudar a instalação principal. Sintaxe, 3 testes das regras (14 verificações) e 1 teste da migração em SQLite (6 verificações) passaram na execução 47756640915.
- A migração foi aplicada e revertida somente no SQLite em memória do CI; não foi aplicada em produção nem validada em MySQL. Corrigir a dependência bloqueada e executar o CI completo continua obrigatório antes da publicação.
