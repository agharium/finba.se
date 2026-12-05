# Deployment

Production hosting for Finba.se on Google Cloud Run.

Run build commands from the repository root. The Cloud Run scripts and instructions below document the existing deployment. They will need replacement for the planned ElectricHost VPS migration.

| Piece | Choice |
| --- | --- |
| Compute | Google Cloud Run (`southamerica-east1`) |
| App hostname | `https://app.finba.se` |
| Database | Supabase PostgreSQL |
| File storage | Supabase Storage via Laravel disk `finba` |
| Email | Resend |
| Auth | Email/password + Google OAuth |
| DNS | Cloudflare |
| Container | FrankenPHP (Caddy + PHP 8.4) on `$PORT` |

This guide documents how to deploy and operate the service. It does not provision GCP resources automatically.

Related docs: [architecture.md](architecture.md), [storage.md](storage.md), [pwa.md](pwa.md), [testing.md](testing.md).

## Architecture constraints

- Cloud Run containers are stateless and ephemeral.
- Do not store user uploads on the container filesystem. Use `FINBA_STORAGE_DISK=finba`.
- Sessions and cache use the `database` driver so state is shared across instances.
- Beta queues use `sync` (no dedicated worker service).
- No application scheduler is required yet.
- Migrations run through Cloud Run Job `finba-migrate`, never on every web boot.
- Logs go to stderr and into Cloud Logging.
- Health check: `GET /up`.

Production environment variables must be changed manually in Cloud Run / Secret Manager. Do not bake secrets into images or client-side assets.

## 1. GCP project bootstrap

```bash
gcloud auth login
gcloud config set project PROJECT_ID

gcloud services enable \
  run.googleapis.com \
  artifactregistry.googleapis.com \
  cloudbuild.googleapis.com \
  secretmanager.googleapis.com
```

Preferred region: `southamerica-east1`. Service name: `finba`.

```bash
gcloud artifacts repositories create finba \
  --repository-format=docker \
  --location=southamerica-east1 \
  --description="Finba.se application images"
```

## 2. Build the image

From the repository root:

```bash
GIT_SHA=$(git rev-parse --short HEAD)

gcloud builds submit \
  --tag southamerica-east1-docker.pkg.dev/PROJECT_ID/finba/app:$GIT_SHA
```

Or use the deployment script from the repository root:

```bash
PROJECT_ID=PROJECT_ID ./scripts/deploy-cloud-run.sh
```

The script resolves the repository root and uses that Dockerfile / Cloud Build context.

The multi-stage `Dockerfile`:

1. Builds Vite assets.
2. Installs Composer production dependencies.
3. Runs FrankenPHP as non-root on `$PORT` (default `8080`).
4. Does not copy `.env`.
5. Does not bake config caches; the entrypoint runs `php artisan optimize` with runtime env/secrets.

### Local image validation

When Docker is available (from the repository root):

```bash
docker build -t finba:local .
docker run --rm -p 8080:8080 \
  --env-file .env \
  -e PORT=8080 \
  -e APP_ENV=production \
  -e APP_DEBUG=false \
  -e LOG_CHANNEL=stderr \
  finba:local
```

Verify:

- `curl -i http://127.0.0.1:8080/up` returns 200
- Login page and `/build/...` assets load
- Logs appear on container stdout/stderr

## 3. Non-secret environment variables

Set on the Cloud Run service:

```env
APP_NAME=Finba.se
APP_ENV=production
APP_DEBUG=false
APP_URL=https://app.finba.se
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
LOG_CHANNEL=stderr
LOG_LEVEL=info

# Leave ASSET_URL unset unless assets are served from another intentional origin.
# Relative panel logos (/images/logo/*) follow the browser host.

# APP_VERSION defaults to the repository VERSION file.
APP_BUILD=
GIT_SHA=

DB_CONNECTION=pgsql
DB_SSLMODE=require
DB_PORT=5432

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
CACHE_STORE=database
QUEUE_CONNECTION=sync

FILESYSTEM_DISK=local
FINBA_STORAGE_DISK=finba

MAIL_MAILER=resend
MAIL_FROM_ADDRESS=noreply@your-verified-domain
MAIL_FROM_NAME=Finba.se

FINBA_FEEDBACK_RATE_LIMIT=8
FINBA_FEEDBACK_MAX_ATTACHMENT_KB=2048

# Independent Geo API
GEO_BASE_URL=https://api.agharium.dev/geo
GEO_CACHE=true
GEO_CACHE_COUNTRIES_TTL=86400
GEO_CACHE_COUNTRY_TTL=86400
GEO_CACHE_REGIONS_TTL=86400
GEO_CACHE_REGION_TTL=86400
GEO_CACHE_CITY_TTL=86400
```

Inject the key issued for the independent Geo API as `GEO_INTERNAL_API_KEY` from Secret Manager into the Laravel runtime. See [geo.md](geo.md).

`scripts/deploy-cloud-run.sh` updates `APP_BUILD`, `GIT_SHA`, and `APP_VERSION` on each deploy.

## 4. Secret Manager

Create secrets outside the repository:

```bash
printf '%s' 'VALUE' | gcloud secrets create SECRET_NAME --data-file=-
printf '%s' 'NEW_VALUE' | gcloud secrets versions add SECRET_NAME --data-file=-
```

| Secret name | Env var |
| --- | --- |
| `finba-app-key` | `APP_KEY` |
| `finba-db-host` | `DB_HOST` |
| `finba-db-database` | `DB_DATABASE` |
| `finba-db-username` | `DB_USERNAME` |
| `finba-db-password` | `DB_PASSWORD` |
| `finba-resend-api-key` | `RESEND_API_KEY` |
| `finba-google-client-id` | `GOOGLE_CLIENT_ID` |
| `finba-google-client-secret` | `GOOGLE_CLIENT_SECRET` |
| `finba-supabase-storage-access-key-id` | `SUPABASE_STORAGE_ACCESS_KEY_ID` |
| `finba-supabase-storage-secret-access-key` | `SUPABASE_STORAGE_SECRET_ACCESS_KEY` |
| `finba-supabase-storage-region` | `SUPABASE_STORAGE_REGION` |
| `finba-supabase-storage-bucket` | `SUPABASE_STORAGE_BUCKET` |
| `finba-supabase-storage-endpoint` | `SUPABASE_STORAGE_ENDPOINT` |
| `finba-feedback-email` | `FINBA_FEEDBACK_EMAIL` |

```bash
gcloud run services update finba \
  --region southamerica-east1 \
  --update-secrets=APP_KEY=finba-app-key:latest,DB_PASSWORD=finba-db-password:latest
```

Grant the runtime service account `roles/secretmanager.secretAccessor` on each secret. Never expose storage credentials, Resend keys, or `APP_KEY` through `VITE_*` variables.

## 5. Baseline Cloud Run deploy

```bash
gcloud run deploy finba \
  --image southamerica-east1-docker.pkg.dev/PROJECT_ID/finba/app:GIT_SHA \
  --region southamerica-east1 \
  --platform managed \
  --allow-unauthenticated \
  --port 8080 \
  --memory 1Gi \
  --cpu 1 \
  --min-instances 0 \
  --max-instances 3 \
  --concurrency 40 \
  --timeout 60
```

| Setting | Suggestion |
| --- | --- |
| CPU | 1 |
| Memory | 1 GiB |
| Min instances | 0 (raise to 1 if cold starts hurt OAuth) |
| Max instances | 2–5 |
| Concurrency | 20–40 |
| Timeout | 60s |

Public unauthenticated access is required for login, PWA assets, and OAuth callbacks.

## 6. Database

- Use `DB_SSLMODE=require`.
- Prefer the Supabase transaction pooler for Cloud Run.
- Keep max instances × concurrency conservative to avoid exhausting Postgres connections.
- Do not embed certificates or passwords in the image.

Validate storage separately with:

```bash
php artisan finba:storage-check
```

Do not run that command during image build.

## 7. Sessions, cache, queues

| Concern | Beta choice |
| --- | --- |
| Sessions | `database` |
| Cache | `database` |
| Queue | `sync` |
| Scheduler | not required |

```env
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
SESSION_DOMAIN=null
```

Laravel trusts proxies in `bootstrap/app.php` so HTTPS and `X-Forwarded-*` headers work behind Cloud Run, Cloudflare, and load balancers.

## 8. Migration job

```bash
PROJECT_ID=PROJECT_ID IMAGE=IMAGE_URL ./scripts/migrate-cloud-run.sh --create
PROJECT_ID=PROJECT_ID ./scripts/migrate-cloud-run.sh --yes
```

```bash
gcloud run jobs create finba-migrate \
  --image IMAGE \
  --region southamerica-east1 \
  --command php \
  --args artisan,migrate,--force

gcloud run jobs execute finba-migrate \
  --region southamerica-east1 \
  --wait
```

## 9. Custom domain

Host: `app.finba.se`.

Cloud Run native domain mapping is not available in every region. Do not assume a raw Cloudflare CNAME to `*.run.app` is always correct for Host/TLS.

Recommended path:

1. Google Cloud external Application Load Balancer
2. Serverless NEG → Cloud Run `finba`
3. Google-managed TLS certificate for `app.finba.se`
4. Cloudflare DNS to the load balancer
5. Confirm TLS mode compatibility with Cloudflare proxy settings

Domain checklist:

- [ ] Service healthy on `run.app`
- [ ] Certificate issued for `app.finba.se`
- [ ] `APP_URL=https://app.finba.se`
- [ ] `GOOGLE_REDIRECT_URL=https://app.finba.se/auth/google/callback`
- [ ] `ASSET_URL` unset unless a dedicated CDN is intentional
- [ ] Proxy forwards `X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-Port`
- [ ] Google OAuth origins/redirect updated
- [ ] Resend domain verified
- [ ] Secure cookies on HTTPS
- [ ] No mixed-content assets or `http://*.run.app` logo URLs
- [ ] PWA manifest/`start_url` resolve on the custom host

## 10. OAuth, mail, and storage URLs

Google Cloud Console:

- Authorized JavaScript origins: `https://app.finba.se`
- Redirect URI: `https://app.finba.se/auth/google/callback`

```env
APP_URL=https://app.finba.se
GOOGLE_REDIRECT_URL=https://app.finba.se/auth/google/callback
```

Filament SPA mode excludes `/auth/google/*` so Livewire does not fetch the Socialite redirect. The Google login control uses a full browser navigation.

Storage:

```env
FINBA_STORAGE_DISK=finba
```

Persist object paths in the database, never public URLs. Production forces HTTPS URL generation in `AppServiceProvider`.

## 11. PWA headers

`docker/Caddyfile` and the Laravel routes for `/service-worker.js`, `/manifest.webmanifest`, and `/offline.html` set `Cache-Control: no-cache` with the correct content types. See [pwa.md](pwa.md).

## 12. Backups

Supabase database:

- [ ] Confirm automatic backups / PITR on the current plan
- [ ] Create a manual export before inviting testers
- [ ] Document where the export is stored
- [ ] Practice restore verification at least once

Supabase Storage objects are not included in database backups. Decide retention expectations for `feedback/...` objects before claiming attachment disaster recovery.

## 13. CI/CD

The first beta may use Cloud Build plus `scripts/deploy-cloud-run.sh` manually.

Future improvement: GitHub Actions with Workload Identity Federation, without long-lived JSON service-account keys in GitHub.

## 14. Post-deploy verification

1. `GET /up`
2. Login page and static assets
3. Migrations via `finba-migrate`
4. Register / verify email / password login
5. Google OAuth
6. Feedback + private storage object + email
7. PWA install / offline page
8. Full checklist in [testing.md](testing.md)

### Financial account domain migration

Apply migrations `150000` through `150600` in timestamp order. Validate the cutover against an isolated PostgreSQL 17 copy with representative data. Pause writers running older application code, including queue workers if deployed, before backfill. Apply the migrations and start the matching application version before resuming traffic. The legacy `user_id` columns remain for structural compatibility.

Keep a pre-migration backup and rehearse restore. Migration `150400` deliberately rejects automatic rollback because it moves user settings and permits reuse of operation identifiers in distinct accounts. Once new shared records exist, reconciling accounts, events and settings is required before running an older application against the data.

The panel now uses clean URLs such as `/transactions`. Account selection lives in the authenticated session. Deploy with a shared cache supporting distributed locks and a server-side session driver. Use a normal page load after deployment to initialize a new selection generation. The legacy FK hardening in `150600` acquires table locks when changing the delete rules. Rehearse its runtime on representative data before applying it. The structural down migration would reintroduce the old cascading FKs.

## VPS Coolify com Redis privado

Esta seção descreve a implantação na VPS. As instruções anteriores registram a implantação do repositório no Cloud Run.

### Redis

1. No projeto e ambiente da aplicação, escolha **New Resource → Databases → Redis / Valkey**. Selecione a VPS e o mesmo destino de rede Docker do web e do worker.
2. Em **General**, selecione Redis e fixe a imagem `redis:8.2.11-alpine`. Mantenha **Access is Public** desativado, deixe **Port mappings** vazio e use apenas o hostname do URL interno. Não copie a URL com credenciais para logs ou para o repositório.
3. Use a senha gerada pelo Coolify. Em **Custom Redis / Valkey configuration**, mantenha a autenticação gerada pelo recurso e configure os itens abaixo. Confirme em **Persistent Storage** que `/data` está em um volume persistente.
4. Em **Resource Limits**, comece com 384 MiB para o container. Em **Healthcheck**, configure o probe interno com autenticação e intervalo de 10 s. Inicie o serviço e confirme que está saudável antes de alterar o Laravel.

```conf
dir /data
appendonly yes
appendfsync always
maxmemory 128mb
maxmemory-policy noeviction
```

O Coolify adiciona a senha quando a configuração personalizada não contém `requirepass`. A porta interna padrão é 6379. O destino privado, o armazenamento e a autenticação são descritos no [guia do Redis no Coolify](https://coolify.io/docs/databases/redis) e na [documentação de redes](https://coolify.io/docs/services/configuration/networking).

### Aplicação e worker

Em **Environment Variables** do web e do worker, defina os mesmos valores de runtime. Preserve o `APP_KEY` existente, as credenciais de PostgreSQL e a configuração segura do cookie. Configure a senha Redis como segredo. Use uma instância Redis dedicada ao ambiente.

```dotenv
SESSION_DRIVER=redis
SESSION_CONNECTION=sessions
SESSION_BLOCK_STORE=redis-locks
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_PREFIX=finba-session:
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=<hostname-interno-coolify>
REDIS_PORT=6379
REDIS_USERNAME=default
REDIS_PASSWORD=<segredo-configurado-no-coolify>
REDIS_PREFIX=finba-production-
REDIS_CACHE_DB=1
REDIS_SESSION_DB=2
REDIS_LOCK_DB=3
REDIS_QUEUE_DB=4
REDIS_QUEUE=default
REDIS_QUEUE_RETRY_AFTER=90
QUEUE_CONNECTION=sync
QUEUE_FAILED_DRIVER=database-uuids
```

No Docker Compose do recurso Laravel, configure um segundo serviço com a mesma imagem, rede e variáveis. Para recursos separados, use o mesmo destino Docker e configure o comando abaixo como **Start Command**, sem domínio ou porta publicados para o worker. O entrypoint da imagem encaminha o comando ao processo final. Em Compose, ajuste `restart: unless-stopped` e `stop_grace_period: 75s`. Desabilite a sonda HTTP herdada no worker ou substitua por uma sonda do processo, pois o worker não serve HTTP. Use `GET /up` no web, que verifica as conexões Redis habilitadas, e monitore a fila com `php artisan queue:monitor redis:default --max=100` e `php artisan queue:failed`.

```sh
php artisan queue:work redis --queue=default --sleep=1 --tries=3 --backoff=5 --timeout=60 --memory=128 --max-time=3600
```

O timeout de 60 s fica abaixo de `retry_after=90`. Reserve inicialmente 192–256 MiB para um worker. Para liberar workers antigos de forma graciosa, use `php artisan queue:restart` com o mesmo cache Redis e permita que os containers concluam o job antes do SIGKILL. Evite executar `cache:clear` ao mesmo tempo, pois o sinal de reinício também usa o cache. Atualmente não há rotinas no scheduler do aplicativo que exijam um processo dedicado. Se forem adicionadas, use um único `schedule:work` ou tarefa configurada no Coolify, com o mesmo ambiente.

### Ordem de implantação e indisponibilidade

1. Suba e verifique Redis. Confira a extensão com `php --ri redis` na imagem nova e valide a configuração no ambiente isolado.
2. Após backup e autorização do ambiente, aplique as migrations pendentes usando a versão nova da aplicação. Execute `php artisan migrate:status` e `php artisan migrate --force` em uma tarefa controlada, fora do boot do web.
3. Suba o web com sessões e locks Redis em todas as réplicas, mantenha a fila síncrona e faça a validação entre abas. A troca de backend exige novo login e recarga de telas anteriores. Evite servir simultaneamente réplicas com backends de sessão distintos.
4. Suba o worker e valide seu funcionamento. Só então altere `QUEUE_CONNECTION=redis` no web e no worker. Acompanhe erros, fila, falhas e memória.
5. Em manutenção planejada do Redis, pause o tráfego de gravação e deixe os workers drenar antes da reinicialização. AOF preserva dados no volume, mas uma instância única não fornece alta disponibilidade. Com `noeviction`, o Redis rejeita escritas ao atingir o limite em vez de expulsar sessões, locks ou jobs silenciosamente. Monitore `used_memory`, memória RSS, disco e falhas de AOF. As requisições que não conseguem iniciar a sessão ou adquirir seu lock falham antes de executar a operação. Use `php artisan cache:clear redis` exclusivamente no banco dedicado ao cache.

### Configuração copiável dos processos

Crie uma aplicação **Docker Compose** com a imagem imutável do release em `FINBA_IMAGE`. Configure o domínio HTTPS apenas para `web`, na porta interna 8080. Mantenha o origin sem porta publicada no host. O Laravel confia nos cabeçalhos encaminhados, portanto restrinja o acesso ao origin ao proxy autorizado. Conecte o Compose ao mesmo destino privado do Redis e mantenha a saída para PostgreSQL. [Compose no Coolify](https://coolify.io/docs/applications/builds/docker-compose) · [Healthchecks no Coolify](https://coolify.io/docs/applications/configuration/health-checks)

```yaml
services:
  web:
    image: ${FINBA_IMAGE:?configure a imagem do release}
    restart: unless-stopped
    expose: ["8080"]
    env_file: [.env]
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://127.0.0.1:8080/up"]
      interval: 30s
      timeout: 5s
      start_period: 40s
      retries: 3
  worker:
    image: ${FINBA_IMAGE:?configure a imagem do release}
    restart: unless-stopped
    stop_grace_period: 75s
    env_file: [.env]
    command: ["php", "artisan", "queue:work", "redis", "--queue=default", "--sleep=1", "--tries=3", "--backoff=5", "--timeout=60", "--memory=128", "--max-time=3600"]
    healthcheck:
      test: ["CMD", "php", "-r", "exit(str_contains(file_get_contents('/proc/1/cmdline'), 'queue:work') ? 0 : 1);"]
      interval: 30s
      timeout: 5s
      start_period: 40s
```

Use o arquivo de runtime gerado pelo Coolify, fora do Git. Em **Environment Variables**, acrescente aos valores Redis anteriores as variáveis abaixo e preserve os segredos de OAuth, e-mail, Geo e armazenamento. Use a mesma chave Laravel e os mesmos valores de sessão, cache e Redis em todas as réplicas. Sessões, filas e logs não precisam de volume no web ou no worker. Preserve `/data` no Redis e o backend de arquivos usado pela aplicação.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://app.finba.se
APP_KEY=<chave-existente>
PORT=8080
LOG_CHANNEL=stderr
LOG_LEVEL=info
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
DB_CONNECTION=pgsql
DB_HOST=<host-do-projeto-supabase-confirmado>
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=<role-confirmada-no-supabase>
DB_PASSWORD=<segredo>
DB_SCHEMA=public
DB_SSLMODE=require
```

A versão padrão vem de [VERSION](../VERSION) e aparece na página Sobre, no rodapé e no cabeçalho do changelog. Remova uma variável `APP_VERSION` antiga no Coolify ao publicar a beta para que ela não sobrescreva a versão da imagem. Use `APP_VERSION` somente quando precisar de uma sobrescrita explícita. As entradas históricas do changelog preservam a versão registrada em cada lançamento.

### Cutover e recuperação

1. Confirme a imagem e o projeto Supabase. Escolha a conexão direta no botão **Connect** para migrations e backup. Em VPS limitada a IPv4, use o **Session pooler**. Compare a referência do projeto, a role e o host no painel. O nome `postgres` sozinho não identifica o projeto. Remova `DB_URL` quando usar as variáveis individuais para impedir que ele substitua o destino. [Conexões PostgreSQL no Supabase](https://supabase.com/docs/guides/database/connecting-to-postgres)
2. Suba o Redis privado e verifique autenticação, volume, memória e healthcheck. Suspenda gravadores antigos e confira a conexão efetiva com o comando abaixo antes de migrar.
3. Faça backup pelo Supabase. Para uma cópia lógica adicional do esquema da aplicação, configure as variáveis `PG*` e um `PGPASSFILE` com permissão `0600`, valide o arquivo e ensaie a restauração em outro banco. [Backup e restore no Supabase](https://supabase.com/docs/guides/platform/migrating-within-supabase/backup-restore)
4. Com autorização, aplique as migrations uma vez e confira o status. O web e o worker preparam caches ao iniciar.
5. Inicie o web com `QUEUE_CONNECTION=sync`, verifique `/up` e faça a homologação. Inicie o worker Redis, confirme o processo, a conexão e a telemetria. Só então use `QUEUE_CONNECTION=redis` e recarregue web e worker juntos. Mantenha o scheduler desligado neste release, pois `schedule:list` está vazio.
6. Em caso de falha, mantenha as escritas suspensas e apure o que ocorreu após o backup. Depois de `150400`, restaure um backup em destino separado ou avance com uma correção que preserve as novas escritas. Valide o destino antes de redirecionar o tráfego. Preserve o volume Redis e drene o worker antes de voltar a `sync`. Jobs pendentes continuam no DB 4. Uma troca de backend de sessão exige novo login.

```sh
docker compose run --rm --no-deps web php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
echo json_encode([
    "host" => $db->getConfig("host"),
    "port" => $db->getConfig("port"),
    "role" => $db->getConfig("username"),
    "identity" => $db->selectOne("select current_database() as database, current_schema() as schema"),
], JSON_PRETTY_PRINT), PHP_EOL;
' &&
docker compose run --rm --no-deps web php artisan migrate:status
```

Com o destino e as credenciais de backup confirmados separadamente:

```sh
umask 077 &&
pg_dump --schema=public --format=custom --file=finba-pre-release.dump &&
pg_restore --list finba-pre-release.dump >/dev/null
```

Após validar o backup e receber autorização:

```sh
docker compose run --rm --no-deps web php artisan migrate --force &&
docker compose run --rm --no-deps web php artisan migrate:status
```

### Checklist de homologação funcional

- [ ] HTTPS, `/up`, login, cookies seguros e assets no domínio público.
- [ ] Duas contas nas mesmas URLs e isolamento de categorias, pessoas, movimentações e dashboard.
- [ ] Criar conta, aceitar convite como MEMBER, alterar um registro e conferir a autoria.
- [ ] Abrir uma modal em uma aba, trocar de conta na outra e confirmar o 409 sem gravação. Repetir A → B → A e revogar o MEMBER com a sessão aberta.
- [ ] Conferir reserva, entrega parcial e integral de dízimo, cancelamento, reabertura e indicador de primícias.
- [ ] Confirmar worker, `queue:monitor`, `queue:failed` e drenagem antes de desligar o worker antigo.
- [ ] Verificar Redis privado, memória, AOF, erros e readiness. Simulações de esgotamento e indisponibilidade ficam no ambiente descartável.
