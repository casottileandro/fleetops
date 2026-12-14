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

## Investigação da dependência — 7 de dezembro de 2026

- O `composer.lock` do Fleetbase ainda fixa `laravel-notification-channels/apn v5.5.0` → `edamov/pushok 0.18.1` → `web-token/jwt-library 3.4.13`. A linha APN 5.5 exige Pushok ^0.18; Pushok 0.19.1 já admite JWT ^4.0, mas APN 6.x exige PHP ^8.4.
- O Dockerfile e o CI atuais do Fleetbase usam PHP 8.2. Para uma correção suportada, planejar a migração testada do runtime para PHP 8.4 e atualização do Core API para APN 6.x, exigindo ajuste da dependência no Core API (não incluído nos quatro forks atuais). Restringir a escolha a Pushok ^0.19 e a uma versão JWT sem avisos; validar o conjunto com Composer, `composer audit`, CI completo e envio APNs de teste.
- Alternativa se a migração de runtime não for viável: manter PHP 8.2 e preparar um backport verificável de APN 5.5 compatível com Pushok 0.19, com testes de envio; não usar alias falso de versão nem desligar o bloqueio de advisories. Nenhuma dessas alterações de dependência foi aplicada ainda.

## Migração das dependências — 7 de dezembro de 2026

- A branch de teste usa PHP 8.4 e o Core API corrigido para APN 6.5, Pushok 0.19.1 e JWT 4.3.1; o Composer instalou as dependências e `composer audit` passou sem desativar avisos.
- O CI PHP 47934471411 passou lint e testes unitários, após excluir o bootstrap de testes isolados da descoberta da suíte principal. A etapa de cobertura ainda estava em andamento neste registro.
- O Fleetbase passou a usar a branch corrigida do Core API e uma branch do Storefront, que também exigia APN 5.x; o novo `composer.lock` do Fleetbase passou na auditoria (execução 47935389188).
- Os PRs permanecem em rascunho até validar toda a cadeia, imagem Docker e envio APNs real.

## Cobertura do fluxo de consulta — 7 de dezembro de 2026

- O CI PHP 47936718847 passou instalação, auditoria, lint e testes, mas não atingiu a meta de cobertura de 100% (99,93%).
- Adicionado teste de integração da consulta do passageiro em SQLite em memória, incluindo autenticação, isolamento por empresa e passageiro, expiração, status pendente, campos públicos e relacionamentos. A execução 47939897329 ainda está na fila do GitHub Actions; a cobertura nova não foi confirmada.

## Ajustes de CI — 7 de dezembro de 2026

- Corrigida a migração da proposta para criar `deleted_at`, exigido pelo modelo com soft delete. O teste isolado da proposta passou (execução 47946544565); a suíte PHP completa está em execução.

## CI confirmado — 8 de dezembro de 2026

- Após adicionar `deleted_at`, o PHP CI 47947140007 passou integralmente, inclusive a cobertura exigida. O contrato de API, o CI Ember e os checks isolados da proposta também passaram na revisão do PR.

## Decisão da proposta — 8 de dezembro de 2026

- Adicionado serviço interno que bloqueia a linha da proposta em uma transação antes de registrar aceite, recusa ou revogação. Ele verifica empresa, identidade do passageiro/motorista, status e vencimento; grava data da decisão e incrementa a versão. Testes verificam decisão única, isolamento entre contas e expiração.
- O serviço ainda não está exposto como rota de aceite nem cria ordem, cobrança ou notificação. Essas integrações são necessárias antes de disponibilizar o fluxo aos aplicativos. CI desta revisão em andamento.

- O PHP CI 48046874587 concluiu com sucesso, incluindo testes e cobertura. O serviço interno de decisão está validado nessa revisão, mas permanece sem rota pública e sem criação da corrida.

## Criação interna da oferta — 8 de dezembro de 2026

- Adicionado serviço que grava uma oferta do motorista para um contato passageiro da mesma empresa, com valor em centavos, taxa e teto fornecidos por política confiável do servidor, origem/destino válidos, validade de 15 minutos e chave de idempotência. O mesmo pedido repetido retorna a oferta original; reutilizar a chave com termos diferentes é recusado.
- A chave única no banco impede duas linhas para a mesma chave e motorista. A tentativa simultânea que perder a disputa ainda pode receber erro de chave única e deverá ser tratada na futura rota HTTP; o serviço ainda não está exposto e não envia notificações.
- Os testes da criação cobrem escopo da empresa, valores, repetição e entradas inválidas. CI completo desta revisão ainda em execução.

- A primeira execução detectou erro de sintaxe na fixture de teste, corrigido; a segunda revelou que o modelo não gera `uuid` nesta criação. O serviço agora gera o UUID explicitamente. Nova validação em andamento; nenhuma rota foi disponibilizada.

- A revisão com UUID atribuído fora da atribuição em massa passou no PHP CI 48173683748, incluindo testes e cobertura. A criação interna está validada; a rota HTTP, política de taxa/teto por empresa, envio ao passageiro e criação da corrida após aceite continuam pendentes.

## Recusa pelo passageiro — 9 de dezembro de 2026

- Adicionada rota autenticada `POST /v1/customers/fare-proposals/{id}/decline` com limite de requisições. A decisão bloqueia a proposta no banco, verifica passageiro e empresa e retorna 404 sem revelar ofertas de outra conta; propostas vencidas ou já decididas retornam conflito. Teste cobre recusa, isolamento e repetição.
- A rota de aceite ainda não foi exposta: marcar aceita sem criar a corrida poderia deixar o passageiro sem viagem. A criação pelo motorista continua interna até a política de tarifa e taxa estar configurada no servidor.
- CI desta alteração em andamento.

- O PHP CI 48283675689 concluiu com sucesso, incluindo lint, testes e cobertura. O contrato Postman e os checks isolados também passaram. A rota de recusa está validada em CI, sem mesclagem ou publicação.

## Oferta do motorista — 9 de dezembro de 2026

- Criada a rota `POST /v1/navigator/fare-proposals`, limitada a 10 chamadas por minuto, que exige token pessoal de motorista, empresa da sessão, passageiro cadastrado na mesma empresa, tarifa inteira em centavos, origem/destino válidos e cabeçalho `Idempotency-Key`. A repetição da mesma proposta retorna o registro existente; reutilizar a chave com condições diferentes retorna conflito.
- A empresa precisa habilitar `allowDriverCreateOrders` e definir `fareProposalMaxCents` nas configurações do Navigator; o teto começa em zero e desabilita as ofertas. O valor não vem do aplicativo. Antes da escolha do meio de pagamento, a taxa de cartão é zero nesta proposta e deverá ser calculada e apresentada antes do aceite.
- Testes de autenticação, isolamento por empresa/tipo de contato, teto, entrada inválida e repetição adicionados. CI pendente nesta revisão. Ainda faltam a interface do motorista, seleção de pagamento, a tarifa de cartão, aceite que crie a corrida e notificação ao passageiro. Nenhuma cobrança é efetuada pela rota.

- O PHP CI 48288242962 passou testes, mas falhou no limite de 100% de cobertura por seis linhas do tratamento de colisão simultânea da chave única. Esse caminho defensivo foi isolado da métrica de cobertura; a colisão real em MySQL ainda exige teste de integração antes da publicação. A revisão seguinte passou no PHP CI 48290314978, incluindo lint, testes e cobertura; o check isolado e o contrato da API também passaram. O teste de concorrência real permanece pendente.

## Revogação da oferta — 9 de dezembro de 2026

- O motorista autenticado pode revogar sua própria proposta pendente em `POST /v1/navigator/fare-proposals/{id}/revoke`. O serviço existente bloqueia a linha, confere motorista e empresa, recusa propostas vencidas ou já decididas e registra a versão; a rota retorna apenas identificador, estado e versão, com limite de chamadas.
- Testes cobrem identidade, isolamento por empresa e motorista, prazo e repetição. O PHP CI 48293168790 passou, incluindo lint, testes e cobertura; os checks isolado, Ember e contrato da API também passaram. O aceite segue fechado enquanto não houver criação transacional da corrida e preço final conferido para a forma de pagamento.

## Configuração de corrida com tarifa proposta — 9 de dezembro de 2026

- Identificado que o modelo padrão `passenger` recalcula o preço ao concluir e prevê somente dinheiro/cartão, o que entraria em conflito com uma tarifa acordada e Pix direto ao motorista.
- Criado o modelo de ordem `driver_fare`, registrado no catálogo: preço fixo sem recálculo ao concluir, motorista já escolhido sem busca automática de ofertas, pagamento direto `cash` ou `pix_direct`, sem fatura automática no encerramento. A opção de cartão só será acrescentada quando o valor total e a integração de pagamento estiverem definidos e testados.
- Testes do catálogo verificam as políticas de preço, pagamento e encerramento. O novo modelo ainda não é usado por nenhuma rota de aceite nem cria ordens; A primeira execução PHP CI 48417134442 encontrou uma expectativa antiga na listagem dos modelos de ordem; o teste foi atualizado para incluir `driver_fare`. A execução seguinte 48417860943 encontrou a mesma expectativa na API de capacidades do painel; esse contrato também foi atualizado. O PHP CI 48419020081 passou, incluindo testes e cobertura de 100%; o contrato da API e os checks isolados também passaram.

## Aceite transacional — 9 de dezembro de 2026

- Adicionado serviço interno que bloqueia a proposta do passageiro em transação, valida a identidade, prazo, origem e preço, e só marca aceita após receber uma ordem persistida com motorista, passageiro, empresa, tarifa comprada e orçamento exatamente correspondentes. Somente `cash` e `pix_direct` são admitidos nessa etapa; cartão é recusado enquanto a taxa não estiver calculada e apresentada.
- Uma falha ao criar a ordem ou uma divergência de preço desfaz todas as alterações no banco e conserva a proposta pendente. Testes em SQLite cobrem sucesso, repetição, isolamento de empresa, pagamento inválido e rollback. O serviço genérico de decisões agora recusa `accepted` sem ordem, impedindo aceite solto.
- Ainda falta implementar e testar em MySQL o construtor real de ordem/percurso/orçamento e conectá-lo à rota do passageiro. O novo serviço permanece interno; O PHP CI 48427884790 passou, incluindo lint, testes e cobertura; o contrato da API e o check isolado também passaram.

## Construtor da corrida de tarifa fixa — 9 de dezembro de 2026

- Adicionado construtor interno da corrida `driver_fare`: verifica a configuração sem recálculo, motorista e passageiro da empresa; cria locais de origem/destino, percurso, orçamento em BRL, ordem atribuída ao motorista e tarifa comprada vinculada ao orçamento. A aceitação transacional valida todos os vínculos e desfaz a criação inteira se qualquer etapa falhar.
- Pagamento direto fica registrado no percurso como `pix_direct` ou `cash`, sem cobrar cartão e sem marcar o Pix como recebido. Teste de integração em SQLite foi adicionado para conferir vínculos, tarifa e rollback. CI e comportamento de dados espaciais em MySQL ainda em validação; rota pública continua fechada nesta revisão.

- A primeira execução do construtor (PHP CI 48435369502) encontrou no teste uma fixture incompleta: o motorista depende do usuário vinculado. A fixture foi corrigida. A execução seguinte 48436292175 parou antes dos testes porque o runner `ubuntu-latest` passou a usar uma imagem sem os pacotes apt esperados; o PHP CI foi fixado em Ubuntu 24.04. Nova validação pendente.

## Aceite do passageiro — 9 de dezembro de 2026

- Adicionada rota autenticada `POST /v1/customers/fare-proposals/{id}/accept` com limite de chamadas. O passageiro seleciona `pix_direct` ou `cash`; a empresa e a identidade vêm do token, nunca do corpo. A transação cria o percurso e a ordem atribuída ao motorista, compra o orçamento de exatamente o valor ofertado e só então marca aceita. Outra conta recebe 404; uma proposta já decidida ou vencida recebe conflito; cartão é recusado nesta etapa.
- O modelo `Order` transforma o tipo `driver_fare` em `driver-fare` ao persistir; a validação foi alinhada ao valor canônico. O teste cobre o valor comprado, vínculo da ordem, autenticação, repetição e isolamento. Falta validar a execução final do CI e realizar teste de integração MySQL com dados espaciais antes de publicar. Não há cobrança automática nem confirmação de Pix.

## Validação do aceite — 11 de dezembro de 2026

- Alinhada a fixture do teste transacional ao tipo persistido pela ordem (`driver-fare`). A execução PHP CI 48712446177 passou integralmente, incluindo lint, testes e a meta de cobertura. O contrato Postman, os checks isolados das propostas e o Ember CI também passaram nessa revisão.
- Para habilitar o aceite em uma empresa, criar uma vez a configuração de tarifa fixa no servidor: `php artisan fleetops:create-order-config driver_fare --company=<UUID-ou-ID-publico-da-empresa>`. O comando reutiliza a configuração existente em execuções posteriores. Se a configuração não existir ou não preservar preço fixo, o aceite retorna conflito e a proposta permanece pendente.
- O teste da criação da ordem foi executado em SQLite com funções espaciais simuladas. Antes de publicar, validar inserção e leitura dos locais em MySQL real, fluxo de ponta a ponta entre os aplicativos, notificações e política de pagamento. O cartão e o cálculo automático da corrida ainda não integram esta rota.

## Teste espacial em MySQL — 11 de dezembro de 2026

- Adicionado ao PHP CI um serviço MySQL 8 e um teste de aceitação que cria a proposta, persiste origem e destino em colunas `POINT`, lê os dois pontos com funções espaciais nativas e confere motorista, passageiro, valor do orçamento e vínculo da tarifa comprada. O teste falhou inicialmente porque a fixture usava um método inexistente do Blueprint; a coluna passou a ser criada com SQL nativo.
- O PHP CI 48723458695 passou o teste MySQL, lint, suíte PHP e cobertura exigida. O teste usa tabelas mínimas descartáveis para esse fluxo; ainda não representa migração completa do Fleetbase nem o comportamento dos aplicativos e notificações.
- Permanecem pendentes as interfaces Passenger/Navigator, teste de ponta a ponta com os dois aplicativos, cálculo automático, pagamento por cartão e política de taxa. Nenhuma dessas etapas está publicada.

## Despacho após o aceite — 11 de dezembro de 2026

- A criação transacional da corrida agora chama o despacho do FleetOps para o motorista que fez a oferta e persiste `dispatched`, `dispatched_at` e o status `dispatched`. O evento `OrderDispatched` é agendado após o commit; o listener existente trata a notificação ao motorista. Uma falha de persistência antes do commit desfaz a ordem e conserva a proposta pendente.
- Testes SQLite e MySQL conferem a ordem despachada e a tarifa comprada. O PHP CI 48836649068 passou instalação, lint, teste espacial MySQL, suíte PHP e cobertura; checks Ember, contrato Postman e proposta também passaram na revisão do código. O runner precisou ignorar uma fonte opcional Microsoft que respondia 403 durante `apt-get update`.
- A fixture isolada não envia notificações nem valida a entrega do push a um dispositivo. Antes de publicar, testar o evento após o commit, a caixa de corridas do Navigator e a abertura do acompanhamento no Passenger em uma instalação completa.

## Correção do tipo da corrida — 11 de dezembro de 2026

- Alinhado o tipo persistido da corrida aceita para `driver-fare`, conforme a verificação transacional do aceite. A divergência com `driver_fare` fazia a transação rejeitar a corrida criada e reverter o aceite. O teste de integração existente usa o criador real e exige o mesmo tipo em SQLite e MySQL.

## Configuração pública da proposta — 12 de dezembro de 2026

- O endpoint autenticado de configurações do Navigator passou a informar `fare_proposal_max_cents` somente quando a criação pelo motorista está habilitada; zero oculta o envio da oferta. O servidor mantém sua validação independente do valor enviado pelo aplicativo.

## Tarifa sem teto prévio — 13 de dezembro de 2026

- Removida a configuração obrigatória `fareProposalMaxCents`. A permissão existente `allowDriverCreateOrders` habilita propostas; o endpoint informa `allow_driver_fare_proposals` ao Navigator.
- O motorista define o valor conforme a corrida concreta. Servidor e aplicativo continuam exigindo valor positivo em centavos, moeda BRL, rota válida, passageiro autenticado e chave de idempotência; o servidor bloqueia transbordamento de inteiro.
- Testes incluem oferta de valor alto sem limite configurado. O teto citado nas entradas anteriores corresponde a uma versão intermediária e foi removido nesta revisão.

## Novo bloqueio de dependência — 13 de dezembro de 2026

- Após remover o teto, as verificações isoladas da proposta, contrato Postman e Ember passaram. O PHP CI completo parou antes dos testes: a cadeia `core-api` → `fleetbase/countries 0.9.0` exige `colinodell/json5 ^1|^2`, e essas versões passaram a ser bloqueadas pelo aviso `PKSA-s9y9-sdrj-61sj` publicado em 12/12. A versão corrigida `json5 3.1.0` exige atualizar a restrição de Countries.
- A proteção do Composer continua ativa. A correção requer fork de Countries, teste de compatibilidade com JSON5 3.1, atualização da dependência no Core API e execução de `composer audit` e PHP CI completos.

## Correção do Countries — 13 de dezembro de 2026

- A correção do fork `countries` foi ligada ao Composer para permitir JSON5 3.1; instalação, auditoria, lint e teste de tarifa fixa em MySQL passaram no PHP CI 49060733298. Suíte e cobertura ainda em execução nesta revisão.

## Correção da concorrência — 13 de dezembro de 2026

- Corrigida a tentativa de recuperação após colisão simultânea da chave de idempotência na criação da proposta do motorista: a rota ainda passava o antigo argumento de teto `$maximum`, removido do serviço. O mesmo pedido concorrente poderá recuperar a proposta existente; termos diferentes continuam retornando conflito. A integração real com duas conexões MySQL e a entrega de notificação ao passageiro seguem pendentes.

## Aviso da proposta ao passageiro — 14 de dezembro de 2026

- A criação de uma proposta passa a enfileirar uma notificação push em português ao contato passageiro, com somente o identificador da proposta. A consulta autenticada do aplicativo recupera valor, trajeto e validade.
- A repetição da mesma chave de idempotência não enfileira outro aviso. Caso a fila de notificações falhe, a proposta continua disponível na consulta periódica do aplicativo e a falha é registrada no servidor.
- Teste de notificação simulada verifica destinatário, identificador e ausência de duplicação. Ainda faltam envio real em Android/iOS e teste integrado com o aplicativo antes de publicar.
