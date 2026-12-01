# Geo service client

Laravel client for the independent [Geo API](https://github.com/agharium/geo-api). The production base is `https://api.agharium.dev/geo`, with REST endpoints under `/geo/v1/` and a health endpoint at `/geo/health`.

Namespace: `App\Support\Geo`

**The Geo API is the sole source of truth for countries, regions, and cities.**

Business code uses `Geo` / `GeoContract` — never `Http` directly. Finba does not maintain a local geographic catalog, `cities` table, or Sushi country/region datasets.

## Configuration

For local development against the remote API, set these variables in the Laravel environment:

```env
GEO_BASE_URL=https://api.agharium.dev/geo
GEO_INTERNAL_API_KEY=
```

Set `GEO_INTERNAL_API_KEY` to a key issued for development by the Geo API operator. The example leaves the value blank. Laravel sends the configured key as the `X-API-Key` header. An empty value omits the header and is useful only if the selected server permits anonymous requests.

For production, use the same `GEO_BASE_URL` and inject a production key into `GEO_INTERNAL_API_KEY` from the Laravel runtime secret store. Keep the key out of public config, Vite variables, browser responses, Livewire state, and logs. Use the final HTTPS URL because GeoClient does not follow redirects.

To target a private development instance, override `GEO_BASE_URL` with its actual root, such as `http://127.0.0.1:8080`, and use the key accepted by that instance. Include any deployment prefix and omit `/v1`: GeoClient appends endpoint paths itself. Automated tests configure a fake host and key and exercise the production URL shape through HTTP fakes.

The optional HTTP defaults are `GEO_TIMEOUT=5` and `GEO_CONNECT_TIMEOUT=2` (seconds), `GEO_RETRY_ATTEMPTS=2` (total attempts), and `GEO_RETRY_DELAY=100` (milliseconds). Connection failures and HTTP 5xx responses are eligible for retry. Cache defaults are in `config/geo.php`.

### Troubleshooting

- After changing local configuration, run `php artisan config:clear`. Rebuild production config caches and restart long-lived Laravel processes through the normal deployment procedure.
- Check `https://api.agharium.dev/geo/health` for reachability. A healthy service does not verify the Laravel key or the catalog contract.
- Run the following from the repository root to exercise an uncached catalog request with the configured Laravel key:

  ```bash
  php artisan tinker --execute="dump(App\Support\Geo\Facades\Geo::searchCountries('bra')->pluck('code'));"
  ```

- On HTTP 401, verify the runtime secret is present, current, and issued for the selected API. On HTTP 404, verify the base includes the deployment prefix, then check whether the requested catalog ID exists. On HTTP 429, respect the service's `Retry-After` and check the key's quota. On HTTP 3xx, configure the final URL directly.

## Meaning of `geo_city_id`

On `users`, `transactions`, and `people`:

- `geo_city_id` is an **unsigned bigint** storing the **external Geo API city integer ID**
- There is **no database foreign key** (authoritative rows live in the independent Geo catalog)
- Never store a local UUID in `geo_city_id`

Display:

```php
Geo::city($model->geo_city_id); // CityDetail with nested region + country
app(GeoPresenter::class)->fullLabel($model->geo_city_id);
```

Country and region are **not** duplicated on domain tables unless a future querying requirement is explicitly documented.

## Forms

Reusable fields: `App\Support\Geo\Support\GeoFields`

Cascade:

1. `geo_country_code` (form state)
2. `geo_region_id` (form state)
3. `geo_city_id` (form state + persisted)

Changing country clears region and city. Changing region clears city.

Used by profile, onboarding, transactions, and people.

Write validation: `GeoCityResolver::resolveForPersistence()`.

## City search limitation

City options load from `GET /v1/regions/{id}/cities`, then Filament searches locally within that list.

Global `GET /v1/cities/search` is **not** used for selectors because the Go API has no `regionId` filter yet — a limited global search can omit valid cities in the selected region.

### Future Geo endpoints (recommended)

```http
GET /v1/cities/search?q={query}&regionId={id}
GET /v1/regions/{id}/cities/search?q={query}
GET /v1/cities?ids=1001,1002,1003
```

Do not implement these in the Laravel app; they belong in the independent Geo API.

## Caching

Stable lookups use versioned keys (`geo:v2:...`) storing **JSON-safe arrays** (DTOs are hydrated after cache read):

| Lookup | Key |
|--------|-----|
| countries | `geo:v2:countries` |
| country | `geo:v2:country:{CODE}` |
| regions | `geo:v2:regions:{CODE}` |
| region | `geo:v2:region:{id}` |
| city | `geo:v2:city:{id}` |

Implementation uses `Cache::flexible()` (a stale cutoff at twice the fresh TTL) when the cache driver supports it.

Search endpoints are never persisted to cache.

`Geo::cities($regionId)` is **request-memoized only** (not written to the cache store).

`GeoManager` is a **scoped** binding so request memoization does not grow across queue workers.

Invalidate by flushing keys with prefix `geo:v2:` or clearing the configured cache store. If the cached payload shape changes incompatibly, increment `CACHE_VERSION` in `GeoManager`.

## Availability

When Geo is temporarily unavailable:

1. Cached city/country/region details remain usable when present
2. Interactive selectors show a retryable helper message
3. Saved `geo_city_id` values are **never** cleared automatically
4. Labels may show “Location temporarily unavailable”
5. A Geo 404 shows “Location no longer available” without remapping by name
6. Internal credentials and raw HTTP bodies are never exposed

## Timezone boundary

`users.timezone` stores an IANA identifier (e.g. `America/Sao_Paulo`).

When the user selects a city and `users.timezone` is empty, Finba suggests the timezone from `CityDetail::timezone`.

- Application and database timezone remain UTC
- Do not store UTC offsets such as `-03:00`
- Full presentation formatting is a separate task

## Currency (non-geographic)

`resources/data/country-currencies.php` maps ISO country codes to currencies for `MoneyFormatter`. This is **not** a geographic catalog.

## Real API contract (Go)

All successful JSON bodies are **bare** camelCase arrays/objects. There is **no** `{ "data": ... }` envelope.

| Endpoint | Shape |
|----------|--------|
| `GET /v1/countries` | `Country[]` |
| `GET /v1/countries/{code}` | `Country` |
| `GET /v1/countries/search?q=&limit=` | `Country[]` |
| `GET /v1/countries/{code}/regions` | `Region[]` |
| `GET /v1/regions/{id}` | `Region` |
| `GET /v1/regions/search?q=&limit=` | `Region[]` |
| `GET /v1/regions/{id}/cities` | `City[]` |
| `GET /v1/cities/{id}` | `CityDetail` |
| `GET /v1/cities/search?q=&limit=` | `City[]` |

### CityDetail (`GET /v1/cities/{id}`)

```json
{
  "id": 1001,
  "name": "Tramandaí",
  "timezone": "America/Sao_Paulo",
  "region": { "id": 2021, "code": "RS", "name": "Rio Grande do Sul" },
  "country": { "id": 31, "code": "BR", "name": "Brazil" }
}
```

## Package layout

```
app/Support/Geo/
├── Contracts/GeoContract.php
├── DTO/
├── Exceptions/
├── Facades/Geo.php
├── Providers/GeoServiceProvider.php
├── Support/GeoFields.php
├── Support/GeoPresenter.php
├── Support/GeoCityResolver.php
├── GeoClient.php
└── GeoManager.php
```

## N+1 / tables

Dense tables that show city labels for many rows should:

1. Resolve only visible paginated rows
2. Rely on persistent city-detail cache + request memoization
3. Prefer filters built from distinct `geo_city_id` values already on the user’s records

A batch detail endpoint (`GET /v1/cities?ids=…`) is the long-term fix.
