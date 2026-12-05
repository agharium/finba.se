# Changelog

As mudanças seguem as categorias do [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/). A seção Unreleased reúne mudanças cuja publicação ainda precisa ser confirmada. O histórico exibido no produto continua disponível na página de changelog.

## [Unreleased]

## [0.2.0-beta] - 2026-12-05

### Added

- Infraestrutura Redis self-hosted para sessões, cache, locks e filas, com bancos lógicos dedicados e configuração de worker.

- Autoria da última alteração em registros financeiros, incluindo gravações em lote. Nas contas com dois ou mais participantes vigentes, as modais de edição e visualização apresentam a autoria e exibem Sistema na ausência de um nome.
- Seletor de contas financeiras com URLs limpas e última seleção autorizada restaurada após o login. Abas e modais abertas antes de uma troca precisam recarregar para retomar operações.

- Compromissos financeiros e alocação de pagamentos de empréstimos.
- Cadastro rápido de pessoas em formulários financeiros.
- Configuração opcional de contribuições no onboarding e nas preferências, elegibilidade de receitas e despesas, indicador mensal de primícias e ciclo de cálculo de dízimo com reservas, entregas parciais e histórico de operações.
- Página de contas financeiras para criar contas, convidar participantes por e-mail, aceitar ou revogar convites e remover participantes.
- Operações financeiras por conta nos serviços de movimentações, empréstimos, compromissos, parcelas, recorrências e contribuições.
- Comando de indicadores de contribuições com conta e participante informados explicitamente.

### Changed

- Configurações de contribuições e contas a receber passaram para a conta financeira.

- A aplicação Laravel voltou à raiz do repositório como projeto independente. A API Geo passou a ser consumida como serviço separado.
- Dependências atualizadas para Laravel 13 e Filament 5.
- Classificação das categorias de contribuição e acompanhamento das movimentações já contempladas em cálculos concluídos.

### Fixed

- Reaplicação das migrations no PostgreSQL após `migrate:fresh`, inclusive quando funções de triggers de contribuições, tenancy e autoria persistem no esquema.

- Preservação do prefixo da API Geo no consumo do serviço independente.
- Prevenção do reaproveitamento de movimentações reservadas e entregas vinculadas em cálculos de dízimo ativos.

### Security

- Cobertura de regressão para rejeitar operações de sessão quando o Redis atinge o limite de memória ou não consegue fornecer o lock.

- As chaves legadas de usuário impedem exclusões em cascata de registros financeiros no PostgreSQL.

- Atualização das dependências e remoção de credenciais de desenvolvimento embutidas nos modelos de configuração da API Geo.
- Tokens de convite armazenados por hash, com aceite condicionado ao e-mail verificado e uso único. Alterar o e-mail da identidade exige nova verificação.
- Restrições no banco impedem associações financeiras entre contas e alterações diretas da conta proprietária.

## [0.1.0-beta] - 2026-07-15

### Added

- Primeiro beta do Finba.se, com painel de finanças pessoais, movimentações, categorias, pessoas e autenticação.
- Histórico de alterações acessível no produto.
