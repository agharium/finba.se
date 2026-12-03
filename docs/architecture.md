# Architecture

Finba.se is a personal finance application built with Laravel and Filament. It is online-first, mobile-friendly, and installable as a Progressive Web App.

| Item | Value |
| --- | --- |
| Current version | `0.1.0-beta` |
| Stage | Beta |
| Production host | `https://app.finba.se` |
| Primary locales | `pt-BR`, `en` |

## Stack

- PHP 8.4, Laravel 13, Filament 5
- PostgreSQL (Supabase)
- Google Cloud Run (`southamerica-east1`) with FrankenPHP
- Cloudflare DNS / proxy in front of the public host
- Resend for email
- Private file storage via Laravel disk `finba` (S3-compatible Supabase Storage) in production; `local` in development

The Cloud Run deployment documented in this repository uses ephemeral containers and database-backed sessions and cache. The Coolify release target uses private Redis for sessions, cache and locks. Queue dispatch remains synchronous until the Redis worker passes production validation. Migrations run through the Cloud Run Job `finba-migrate`, never on web instance boot. Application logs go to stderr. Health check: `GET /up`.

Related operational docs: [deployment.md](deployment.md), [storage.md](storage.md), [pwa.md](pwa.md), [geo.md](geo.md).

## External Geo catalog

The independent [Geo API](https://github.com/agharium/geo-api) is the **sole geographic source of truth**. Laravel consumes it via `App\Support\Geo` (`Geo` facade).

- Domain tables store only `geo_city_id` as an external integer (users, transactions, people)
- There is no local `cities` table, geographic FK, or Sushi country/region catalog
- Forms use `GeoFields` (`geo_country_code` / `geo_region_id` form state; persist `geo_city_id`)
- Labels use cached `Geo::city()` / `GeoPresenter` — never hidden model accessors that trigger HTTP

See [geo.md](geo.md) for contract, cache TTLs, availability rules, and timezone boundary (`users.timezone`).


## Design principles

- Prefer flexible organization over rigid finance workflows.
- Keep advanced features behind user preference flags (`is_advanced` and related settings).
- Keep business rules in models and services, not in Filament resources.
- Prefer enums over ad-hoc strings.
- Prefer reusable UI building blocks (for example `MoneyInput`).
- Domain decisions come before interface convenience.

## Domain model

### Categories

Organize income and expense activity.

- Parent/child hierarchy
- Types: `INCOME`, `EXPENSE` (a category may allow both)
- Independent income and expense eligibility defaults for the optional contribution module
- Contribution classification is managed in financial settings and resolves along the hierarchy

### People

People represent companies, individuals, institutions, churches, banks, and clients.

- Name
- Types (`INCOME` / `EXPENSE`)
- Optional links to categories

### Category ↔ person

Many-to-many through `category_person` (`user_id`, `category_id`, `person_id`).

Only parent categories are linked directly to people. Subcategories inherit the parent relationship.

### Transactions

Real money movements.

Important fields include amount, type, status, category, person, loan, installment group, installment number, and recurring transaction.

- Types: `INCOME`, `EXPENSE`
- Status: `PENDING`, `PAID`
- The nullable legacy `purpose` remains readable. Current delivery reports classify paid expenses by category.

### Installment groups

An installment plan is owned by `InstallmentGroup`. Each installment is a real `Transaction` linked by `installment_group_id`, with numbering such as `3/12`, monthly due dates, and cent-accurate amount distribution.

Deferred for later: bulk edit of all installments, cancel future installments, early payoff, interest, and credit-card statement flows.

### Tithe calculations

`tithe_calculations` stores period windows and calculated amounts for tithes, offerings, and first fruits.

- Tithe due and the voluntary offering target use realized eligible income minus realized deductible expenses.
- First fruits use `days_in_year / 12` (365 or 366).

### Loans

Borrowed or lent money (`LENT`, `BORROWED`) and accounts receivable (`RECEIVABLE`).

Domain invariant: a `Transaction` only exists when money actually moved.

- Originating a `LENT` loan creates an `EXPENSE` transaction.
- Originating a `BORROWED` loan creates an `INCOME` transaction.
- `RECEIVABLE` sales create a loan without an origin transaction; payments create `INCOME` transactions later.
- Remaining loan balance is always derived from actual repayment transactions — never from expectations alone.

### Commitments

A `Commitment` is an expected financial event (mutable). It replaced the earlier `Reminder` model.

Typical loan flow:

`Loan` → `Commitment` (expected) ↔ allocation ↔ `Transaction` (actual)

- Loan repayment schedules create Commitments, not Transactions.
- Commitments and Transactions are linked through `commitment_transaction` allocations (many-to-many with an allocation amount).
- Partial payments, overpayments, and multiple transactions per commitment are supported.
- Birthday / anniversary notifications are **not** Commitments; they belong on `Person` (e.g. `birth_date`) as follow-up work.

`recurring_transaction_id` remains on Commitments for the planned recurring confirm-pay flow.

### Recurring transactions

Standing expectations such as salary, rent, or utilities.

- Amount modes: `FIXED`, `VARIABLE`
- Variable suggestions should use the average of the last three payments.

Planned payment flow:

`RecurringTransaction` → `Commitment` → confirm pay action → create `Transaction` → update `next_occurrence_at` and commitment state.

The pay control must open a confirmation flow; it must not create a transaction directly.

### Installment purchases

Credit-card style purchases (`InstallmentGroup`) are a separate domain from loan repayment schedules. Installment groups create Transactions for each installment because those purchases are treated as recorded obligations in the existing product flow — do not merge them with loan Commitments.

## Production concerns

### Authentication and URLs

- Google OAuth routes (`/auth/google/*`) are excluded from Filament SPA navigation so the browser performs a full redirect.
- Production must set `APP_URL=https://app.finba.se` and an absolute `GOOGLE_REDIRECT_URL`.
- Leave `ASSET_URL` unset unless assets are intentionally served from another origin.
- Panel logos use relative paths so they follow the public host.
- Laravel trusts forwarded proxy headers so scheme/host/port resolve to the public URL.

### Currency map

`resources/data/country-currencies.php` maps ISO country codes to currencies for `MoneyFormatter`. It is not a geographic catalog.

### Feedback and transparency

Authenticated feedback lives under the Projeto navigation group together with Changelog, Roadmap, and About. Changelog navigation points at the canonical public page [`/changelog`](https://app.finba.se/changelog); see [changelog.md](changelog.md).

- Feedback records store optional private attachment object paths, never public URLs.
- Build metadata comes from `config/finba.php` / `App\Support\ApplicationBuild`.
- Feedback email delivery uses `FINBA_FEEDBACK_EMAIL` when configured.
- Automatic exception monitoring (Sentry) remains deferred.

## Current product focus

1. Beta stabilization (bugs, UX, performance, feedback)
2. Loans and debts (Commitment allocation UX / “did they pay?” flows)
3. Recurring transactions
4. Commitment notifications
5. Person birthday notifications (from `Person.birth_date`, not Commitments)
6. Automatic error monitoring

### Módulo opcional de contribuições

A modalidade ativa é uma configuração do escopo financeiro atual (`user_id`). O perfil e o onboarding usam os mesmos campos e o mesmo serviço. `users.settings.contributions` guarda `enabled`, `tithes`, `offerings`, `firstfruits` e `offering_goal`. Na ausência da configuração nova, `tither = true` preserva o acompanhamento anterior. Usuários novos iniciam com o módulo desabilitado. Desabilitar uma modalidade ou o módulo preserva os registros e as escolhas ocultas.

Categorias têm padrões de elegibilidade independentes para receitas e despesas. A movimentação persiste o valor efetivo sem depender de mudanças futuras no padrão. Um valor legado nulo fica fora do cálculo até reconciliação. A ausência de classificação explícita permite herdar. Um registro de classificação com modalidade nula interrompe a herança. Uma modalidade explícita sobrescreve o ancestral. O relatório de entregas usa a classificação atual das despesas realizadas. Uma contribuição classificada permanece uma despesa financeira e fica fora da base dedutível. `purpose` legado permanece legível e não é usado para inferir a classificação atual.

A base realizada soma receitas elegíveis e subtrai despesas dedutíveis realizadas. `tithed` é derivado das linhas de um cálculo concluído da mesma conta. A base ainda não contemplada exclui essas linhas sem abater entregas antigas. A meta voluntária de ofertas e Primícias usam a base histórica realizada. A fórmula de Primícias usa o dízimo devido vezes 120, dividido por 365 ou 366 na competência. A consulta não registra entregas.

Abrir um cálculo registra a competência, congela os valores da base e reserva as movimentações disponíveis. A reserva ativa é exclusiva e permanece com `tithed = false` até a quitação. Entregas existentes são sugeridas entre despesas de dízimo realizadas desde o início da competência, e uma nova despesa só é criada por uma ação explícita que usa `TransactionService`. Uma entrega ativa só pode estar vinculada a um cálculo. Apenas o valor necessário à quitação é aplicado, sem transportar o excedente. O valor integral continua nos indicadores de entregas reais.

A reabertura mantém a reserva e revalida as entregas, liberando as inválidas. Uma obrigação integralmente coberta após reabertura exige nova confirmação. O cancelamento libera reservas e alocações e preserva snapshots, eventos e movimentações financeiras. Cada ação registra autor e identificador de solicitação para permitir reenvios idempotentes. Os estados de cálculos legados permanecem nulos e o vínculo legado não comprova conclusão.

O dashboard separa base histórica, disponível e reservada. A base reservada é a soma dos snapshots dos cálculos abertos. O saldo aberto usa apenas as entregas aplicadas nesses cálculos. A classificação atual continua determinando o total de despesas entregues, com ou sem vínculo.

#### Sequência de implantação e rollback

1. Conferir esquema, volumes e dados legados no ambiente de destino mediante inventário somente leitura e backup verificável.
2. Aplicar `2026_12_02_140000_add_contribution_configuration`, depois `2026_12_02_140100_add_tithe_calculation_snapshots` e `2026_12_02_140200_add_tithe_reservations_and_deliveries`. Conferir previamente se há snapshots concorrentes da mesma movimentação, pois o índice único não aceita registros ativos duplicados.
3. Implantar o código compatível com as colunas novas. Validar a modal inicial, o Perfil e os totais financeiros. Reconciliar dados legados somente após aprovação.
4. Num rollback operacional, reverter o código e preservar as estruturas aditivas. A remoção física das colunas e tabelas novas só é segura antes de terem dados que devam ser preservados, ou após exportação com restauração verificada. Não voltar a usar o escritor legado de entregas sem revisar os registros produzidos.


Para verificar o fechamento em PostgreSQL, execute `tests/Integration/tithe-postgresql.php` com PHP CLI e PCNTL ligados a um banco isolado chamado `finba_tithe_test` em `127.0.0.1`, em ambiente `testing`, sem URL de conexão e com um esquema vazio. O teste aplica migrations aditivas e abre conexões concorrentes. Ele mantém os dados de verificação no banco descartável.

#### Datas, classificação e reenvios

A competência pertence à obrigação. A despesa registra a data de realização, que pode ser posterior à competência e precisa estar entre seu início e hoje. A alocação afeta o saldo da obrigação original. A despesa aparece no caixa e no total de contribuições do mês em que ocorreu. Adiantamentos anteriores à competência ficam fora do fluxo de confirmação.

Os indicadores históricos aplicam a classificação atual. Cada nova alocação guarda a modalidade, a categoria e a origem consideradas na confirmação. Mudanças posteriores de tipo, hierarquia ou classificação não reescrevem esse fato. Na reabertura, a revalidação incide sobre os fatos financeiros da despesa e seu valor. Cancelar libera a alocação e conserva o registro original. Categorias com histórico ou descendentes devem ser arquivadas. O arquivamento conserva a classificação histórica e retira a categoria das opções de novas movimentações.

A operação guarda um hash da intenção normalizada com a chave da solicitação. Seleções equivalentes independem da ordem ou repetição dos IDs, e valores monetários equivalentes são normalizados para centavos. Um replay devolve o **estado atual** do cálculo originalmente associado sem refazer escritos. Uma chave existente sem hash legado ou com intenção diferente é rejeitada.

A migration `2026_12_02_140300_preserve_tithe_confirmation_context` vem após `140200`. Adiciona colunas nullable, sem backfill, e uma proteção PostgreSQL contra exclusão física de categorias referenciadas por movimentações ou descendentes. Para rollback operacional, preservar a estrutura e impedir o uso concorrente do escritor anterior. O rollback estrutural remove o histórico de contexto confirmado e o controle de intenção e só é apropriado com exportação restaurável ou antes de haver dados novos. Aplique migrations antes de ativar o novo escritor.

Para reconciliar legados, inventoríe elegibilidades nulas e finalidades antigas por conta e competência. Revise os lançamentos com o titular, registre escolhas explícitas de elegibilidade e configure associações atuais após validar seu efeito retroativo. Movimentações sem revisão continuam nulas e o painel sinaliza sua presença. Nenhuma conclusão histórica é inferida automaticamente.

O escopo é `financial_account_id`. Configurações e classificações seguem a conta ativa. A edição de configurações exige o papel MASTER na participação vigente, e a autoria registra a identidade individual do ator.

## Propriedade financeira por conta

`FinancialAccount` é a proprietária de categorias, pessoas, movimentações, empréstimos, compromissos, grupos de parcelamento, recorrências e cálculos de dízimo. Os relacionamentos financeiros exigem a mesma `financial_account_id`. A conta é imutável após a criação. A tabela de participações liga cada identidade à conta com papel MASTER ou MEMBER.

A camada de entrada fornece `FinancialAccountContext` com um ator e uma conta. Os serviços financeiros requerem esse contexto ao ler ou modificar registros. O painel usa URLs limpas e resolve a conta financeira por sessão. O seletor, construído com componentes do Filament, lista apenas participações vigentes. A página **Contas financeiras** administra a conta ativa e seleciona contas recém-criadas.

As escritas que alteram saldos, compromissos, reservas ou configurações bloqueiam a conta na transação e revalidam a participação. A remoção de um membro usa o mesmo bloqueio. Eventos de fechamento mantêm ator e chave de requisição e usam escopo por conta e ator. `completed_by` e `confirmed_by` preservam a identidade da pessoa que executou a ação. A consulta de indicadores usa um único snapshot no PostgreSQL, e o calendário financeiro pertence à conta.

Configurações de contribuições e contas a receber ficam em `financial_accounts.settings` e exigem MASTER para alterações. O onboarding e o perfil mantêm preferências individuais no usuário e passam explicitamente a conta ativa para qualquer configuração financeira autorizada.

### Seleção e autorização no painel

A seleção usa, nesta ordem, a conta autorizada da sessão, a última conta autorizada da preferência pessoal e a conta pessoal. Apenas uma navegação GET pode inicializar ou recuperar a seleção. A troca usa um POST autenticado com CSRF, salva a preferência e recarrega a página. As URLs e os redirecionamentos saem das classes-base de páginas e Resources, sem parâmetros de tenant.

Na versão instalada do Filament 5, `tenantDomain()` com domínio fixo permite rotas sem segmento de tenant, mas o seletor nativo e os geradores de links continuam passando o tenant à URL. O painel usa hospedagem em mais de um host e segue com seleção própria. `Filament::getTenant()` continua disponível, e `ActiveFinancialAccount` deriva o contexto financeiro autorizado da seleção validada. A camada de domínio, os escopos explícitos dos Resources e os relacionamentos seguem pelo identificador da conta. [Proposta comunitária avaliada](https://gist.github.com/eduilson/c0ad57e5c96b6505d643c665e1103d92)

A cada troca, a sessão recebe uma nova geração. O Livewire inclui conta e geração nos metadados do snapshot protegido por checksum. A revalidação verifica tanto a participação vigente quanto a correspondência do snapshot com a sessão antes de hidratar os dados e executar ações. Isso invalida modais antigas e também snapshots da primeira visita em uma troca A → B → A. Uma operação inválida retorna 409 e pede recarga. O servidor não resolve uma conta alternativa durante a operação. O painel usa navegação completa, respostas financeiras privadas sem cache e bloqueio de sessão em um cache que suporte locks distribuídos.

Os serviços mantêm autorização, escopo e locks próprios. Comandos e a futura API podem receber um contexto explícito sem depender da sessão do Filament.

| Operação na conta ativa | MASTER | MEMBER | Sem participação |
|---|---|---|---|
| Operações financeiras disponíveis no painel e consulta de indicadores | Sim | Sim | Não |
| Consultar participantes e configurações vigentes | Sim | Sim | Não |
| Alterar configurações financeiras, emitir/revogar convites ou remover MEMBER | Sim | Não | Não |
| Remover MASTER | Não | Não | Não |

O convite continua exigindo identidade verificada e é aceito por POST. A aceitação redireciona para a página de participantes da conta convidante. A remoção revoga imediatamente novas requisições, e os serviços revalidam a participação quando uma gravação adquire o bloqueio da conta.

As telas existentes são categorias, pessoas, movimentações e contas a receber, além do painel e dos fluxos incorporados de empréstimos, pagamentos, compromissos, parcelamentos e contribuições. As recorrências têm operações no domínio e não têm Resource independente nesta versão. A busca global continua desativada. Não há ações de importação ou exportação financeira instaladas no painel.

### Migração e compatibilidade

| Migration | Efeito |
|---|---|
| `150000` | Cria contas e participações e provisiona uma conta pessoal por usuário. |
| `150100` | Valida vínculos legados e preenche os identificadores de conta. |
| `150200` | Cria os convites com hash, expiração, revogação e autoria. |
| `150300` | Completa o backfill e protege a propriedade e os relacionamentos entre contas. |
| `150400` | Move configurações financeiras remanescentes, aplica unicidade de categorias por conta e vincula eventos e chaves de requisição à conta do cálculo. |
| `150500` | Adiciona a auditoria de última alteração. |
| `150600` | Impede a exclusão em cascata de registros financeiros pelas FKs legadas de usuário. |

As colunas financeiras legadas `user_id` permanecem por compatibilidade estrutural com as tabelas publicadas. Em gravações novas, recebem o ator para satisfazer as FKs e a nulabilidade históricas. O mesmo vale para `category_person.user_id`. Em dados anteriores à migração, o valor identifica o proprietário anterior. Conservar esses valores preserva o vínculo histórico sem reinterpretá-lo como autoria. A migration `150600` troca as FKs legadas para exclusão restrita em PostgreSQL e acrescenta guarda equivalente no SQLite. A autoria histórica continua disponível nos campos próprios de auditoria. Os modelos financeiros leem propriedade apenas por `financial_account_id`.

O rollback após `150400` exige reconciliação. Configurações foram removidas do JSON pessoal, e a mesma chave de requisição pode existir em contas distintas. Um rollback de código deve usar uma cópia com esquema e dados compatíveis ou restaurar backup. Compartilhamentos e escritas posteriores ao backup precisam de tratamento explícito.

### Auditoria de identidade residual

| Ocorrência | Finalidade |
|---|---|
| `financial_account_memberships.user_id`, policies, convites e `personal_user_id` | Identidade participante, controle de acesso e resolução explícita da conta pessoal nos pontos de entrada. |
| `user_id` nas oito entidades financeiras e em `category_person` | Compatibilidade de gravação, preenchimento por ator e dados históricos. O filtro das relações do usuário usa o identificador da conta pessoal. |
| `actor_id`, `completed_by`, `confirmed_by`, `invited_by`, `accepted_by` | Autoria, auditoria e idempotência de operações. |
| `user_id` em sessões, feedback e provedores de autenticação | Identidade pessoal fora do domínio financeiro. |
| `auth()->id()` no perfil | Exclusão da própria identidade em validações de unicidade de e-mail e nome de usuário. |
| `Auth::user()`, `auth()->user()` e equivalentes | Obtenção do ator nos pontos de entrada, apresentação e fluxos de identidade, incluindo idioma, preferências e notificações. |

Migrations históricas e fixtures mantêm referências a `user_id` para reproduzir a estrutura anterior. O comando `finance:contributions {account} {actor} {month}` usa conta e ator explícitos e revalida participação. O repositório não tem um job financeiro ou um agendamento ativo de recorrência. A configuração e edição das recorrências usam o contexto por conta.

### Autoria da última alteração

A migration `150500` adiciona `updated_by` anulável às contas, participações, convites, oito entidades financeiras e relações, classificações, logs, reservas, entregas e eventos dependentes. A FK referencia `users.id` com exclusão restrita. O preenchimento inicial preserva a autoria desconhecida como nula. Remover uma participação não modifica a referência ao usuário.

Após validar a participação, `FinancialAccountContext::write()` disponibiliza o ator somente no escopo da gravação. Os gatilhos atribuem o ator registrado e o horário da alteração no mesmo comando do banco. Também cobrem Query Builder, pivôs, cancelamentos e alocações, preservando o ator e o horário em atualizações que não mudam a linha. As operações de criação de conta ou aceite de convite registram o ator após a autorização correspondente. Uma gravação sem escopo humano recebe autoria nula. Uma rotina executada em linha dentro de uma operação humana pode usar `FinancialWriteAudit::asSystem()` para explicitar a separação.

`updatedBy()` projeta apenas identificador e nome. Em contas com pelo menos dois participantes vigentes, o componente `LastFinancialUpdate` lê o registro persistido ao renderizar o rodapé de edição e visualização. A contagem considera apenas participações e ignora convites. Na próxima renderização após o aceite ou a remoção, o rodapé reflete a composição atual. O registro no banco continua independente da exibição. O horário segue o fuso do usuário ou da aplicação, e a ausência de um nome resolve para Sistema. As listas não carregam autoria por linha. As associações têm auditoria própria, portanto uma alteração restrita ao vínculo atualiza a linha do vínculo.

O PostgreSQL é o banco de produção e a autoria usa uma variável local à transação. Os gatilhos SQLite leem o escopo por funções registradas na conexão da aplicação. Comandos SQL diretos no SQLite precisam abrir essa conexão para gravar nas tabelas auditadas.

### Sessões e locks com Redis

A configuração Redis usa quatro conexões lógicas independentes no mesmo servidor privado. Cache usa DB 1, sessões DB 2, locks DB 3 e filas DB 4. Os números podem ser ajustados por ambiente, e a aplicação recusa sobreposição. A limpeza do cache afeta o banco lógico inteiro, portanto cada ambiente precisa de sua própria instância ou bancos exclusivos. Um prefixo não protege as chaves contra a limpeza do banco lógico.

Todas as instâncias que atendem a mesma sessão compartilham a chave Laravel, o backend de sessões e o armazenamento de locks. O middleware Laravel serializa as requisições da mesma sessão, incluindo a troca de conta e as ações Livewire. O snapshot continua vinculado à geração da seleção e a autorização financeira continua sendo verificada no PostgreSQL. Nenhum resultado financeiro foi introduzido no cache. E-mail de convite e fluxos financeiros continuam síncronos.
