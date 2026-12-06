# Alterações do projeto de corridas

## Em desenvolvimento — 6 de dezembro de 2026

- Adicionada a estrutura de dados para propostas de tarifa criadas pelo motorista, tanto para corridas iniciadas por ele quanto para solicitações do passageiro.
- A proposta guarda valor em centavos, taxa do passageiro e total separados, partes envolvidas, origem, destino, prazo de validade, versão e chave de idempotência.
- Nenhuma rota foi aberta nesta etapa; a tabela não cria ordem, transação ou cobrança. Faltam autorização, transições atômicas, aceite do passageiro, integração dos aplicativos, pagamento e testes de execução do servidor.
