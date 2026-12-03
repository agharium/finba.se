# Testing

## Automated tests

From the repository root:

```bash
composer test
```

`composer test` clears cached Laravel configuration before running the suite. The test configuration uses an in-memory SQLite database. Use `php artisan test --compact` directly when the configuration cache is clear.

Run a focused file or filter when working on a specific area:

```bash
php artisan test --compact tests/Feature/ExampleTest.php
php artisan test --compact --filter=testName
```

Useful operational checks:

```bash
php artisan finba:storage-check
```

See the [Geo troubleshooting guide](geo.md#troubleshooting) for an authenticated catalog check.

## Beta smoke test

Run after a production or staging deploy before inviting testers.

Environment under test:

- URL: ____________________
- Git SHA / APP_BUILD: ____________________
- Tester: ____________________
- Date: ____________________

Mark each item only after manual verification.

### Access and auth

- [ ] `GET /up` returns HTTP 200 without auth
- [ ] Register a new account
- [ ] Email verification link works (`APP_URL` host, HTTPS)
- [ ] Login with email/password
- [ ] Logout
- [ ] Login with Google OAuth
- [ ] Password reset email + flow

### Onboarding and profile

- [ ] First-access onboarding completes
- [ ] Profile locale/location preferences save
- [ ] Navigation reflects preference refresh if applicable

### Core finance flows

- [ ] Create category and subcategory
- [ ] Create person
- [ ] Create normal income
- [ ] Create normal expense
- [ ] Filters by period/category/person/city work
- [ ] Dashboard monthly totals update
- [ ] Create installment transaction; parcels appear (`n/m`)
- [ ] Create receivable sale
- [ ] Partial receivable payment
- [ ] Full receivable payment / closure
- [ ] Tithe / first fruits delivery recorded

### Feedback and storage

- [ ] Submit feedback with screenshot
- [ ] Object appears privately under `feedback/{uuid}/...` in Supabase Storage
- [ ] Database stores object path only (no signed/public URL)
- [ ] Feedback notification email arrives with attachment when configured
- [ ] Soft-deleted feedback does not immediately delete the object (if tested)

### Product surfaces

- [ ] Changelog renders
- [ ] Roadmap renders
- [ ] About page renders with expected public info

### PWA

- [ ] Install affordance appears where expected
- [ ] App launches in standalone display mode after install
- [ ] Service worker updates without sticky stale caches
- [ ] Offline fallback (`/offline.html`) appears when offline
- [ ] Offline does not allow financial mutations

### Mobile and security

- [ ] Mobile layout usable on a phone viewport
- [ ] No mixed-content warnings
- [ ] `APP_DEBUG=false` (no stack traces for normal errors)
- [ ] Session survives requests landing on different Cloud Run instances

### Sign-off

- [ ] Safe to invite limited beta testers
- [ ] Known defects recorded: ____________________

### Financial account migrations on PostgreSQL

In a disposable PostgreSQL instance, create a database named `finba_accounts_validation` and an empty schema named `finba_accounts_legacy`. Set `APP_ENV=testing`, `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_DATABASE=finba_accounts_validation`, and `DB_SCHEMA=finba_accounts_legacy` with the disposable database credentials and a blank `DB_URL`. Run `php tests/Integration/financial-accounts-postgresql.php`. The fixture exercises migration from the legacy schema, the state after the three transition migrations, account backfill, rejection of cross-account updates, invitation acceptance, and the deferred MASTER constraint.

The tithe PostgreSQL integration also races two participants in one account and checks that the base is reserved once, a delivery is allocated once, and the calculation completes. The feature suite exercises shared finance with explicit contexts and calls `finance:contributions` before and after revocation.

The panel feature suite uses clean URLs and replays a Livewire edit snapshot after a session account switch and membership revocation. It also tests shared creation, last-update attribution, finance settings, isolated indicators, and rejection of cross-account form values.

### Redis local e testes de integração

O projeto inclui apenas o Redis em `compose.infra.yaml`. No Fedora com o PHP do sistema, instale `sudo dnf install php-pecl-redis6`, confira com `php --ri redis` e reinicie o PHP-FPM se ele for a SAPI usada. O servidor iniciado por `composer dev` usa a extensão da CLI. O Dockerfile inclui PhpRedis para FrankenPHP e comandos Artisan.

```sh
docker compose -f compose.infra.yaml up -d --wait &&
docker compose -f compose.infra.yaml exec -T redis redis-cli ping
```

O endereço no host é `127.0.0.1:16379`. Para parar, execute `docker compose -f compose.infra.yaml stop`. O volume conserva os dados. Para escolher outra porta local, defina `FINBA_REDIS_PORT` antes de subir o Compose e alinhe `REDIS_PORT` no Laravel.

Em ambiente descartável com PhpRedis e Redis em loopback, use SQLite em memória para o probe de infraestrutura. Os bancos Redis 11–14 abaixo devem pertencer exclusivamente ao teste. O probe executa limpeza no DB 11.

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
SESSION_DRIVER=redis CACHE_STORE=redis QUEUE_CONNECTION=redis \
REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PORT=6379 \
REDIS_CACHE_DB=11 REDIS_SESSION_DB=12 REDIS_LOCK_DB=13 REDIS_QUEUE_DB=14 \
REDIS_PREFIX=finba-isolated- FINBA_DISPOSABLE_REDIS=1 \
php tests/Integration/redis.php
```

Use uma chave de aplicativo de teste e as mesmas variáveis para repetir `FinancialPanelTenancyTest.php` e `FinancialAccountsTest.php` com Redis. A suíte convencional mantém os drivers isolados de `phpunit.xml`.

### Reaplicação de migrations no PostgreSQL 17

Execute `tests/Integration/migration-replay-postgresql.php` somente com uma instância descartável. O script exige `APP_ENV=testing`, PostgreSQL em `127.0.0.1`, banco vazio `finba_migrations_validation`, esquema `public`, `DB_URL` vazio e opt-in explícito. Configure somente as credenciais da instância descartável.

```sh
APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 \
DB_DATABASE=finba_migrations_validation DB_SCHEMA=public DB_URL= \
FINBA_DISPOSABLE_POSTGRES=1 php tests/Integration/migration-replay-postgresql.php
```

O teste aplica as migrations a partir de um banco vazio, executa `migrate:fresh` duas vezes consecutivas no mesmo banco e confere as 16 funções e os 35 triggers do Finba. Também verifica a preservação de funções independentes no esquema principal e em outro esquema. O Laravel remove as tabelas e seus triggers durante `migrate:fresh`. As funções PostgreSQL independentes permanecem, e as migrations do Finba reutilizam as assinaturas com `CREATE OR REPLACE FUNCTION`.

O teste reverte e reaplica a auditoria depois de retirar a migration dependente `150600`. Em um segundo esquema, reverte as migrations de integridade, provisionamento e confirmação de dízimo na ordem de dependências e reaplica todas. A migration `150400` exige reconciliação de dados para retorno estrutural e, por isso, os rollbacks anteriores a ela são testados a partir de um esquema que parou antes desse ponto. Para a atualização com dados legados representativos, execute também `tests/Integration/financial-accounts-postgresql.php`.

O probe Redis reduz temporariamente o limite de memória da instância descartável e verifica que uma requisição não executa a operação quando o lock falha. O limite é restaurado ao final. O smoke da imagem final usa Redis autenticado e PostgreSQL em rede Docker interna, executa migrations uma vez e verifica `/up`, `/login`, assets Vite/Filament e o comando do worker. O checklist de implantação cobre a homologação na VPS.
