# AGENTS Guide (cbr-currencies)

## Scope and source of truth
- Single Symfony 8 / PHP 8.5 application in the repository root (`src/`, `config/`, `tests/`, `docker/`).
- When docs conflict, trust runtime config/code first: `config/packages/*.yaml`, `config/routes/*.yaml`, `config/services.yaml`, `src/**`, `docker-compose.yaml`.
- Keep this file in sync with the code: if you change a class name, path, Docker setup or Make target mentioned here, update this file in the same commit.

## Big picture architecture
- HTTP entrypoint: `GET /api/v1/cbr/rates/{date}/{code}/{baseCode?}` in `src/Controller/CbrController.php`
  (the `/api/v1` prefix comes from `config/routes/attributes.yaml`, the controller itself is mapped to `/cbr`).
- API flow: controller -> `CbrRatesValidator` -> `CbrRatesCalculator` -> `CachedRatesProvider` -> `CbrRatesSupplier` -> cbr.ru.
- Responsibilities:
  - `RatesProviderInterface` — fetch a daily snapshot (`CbrRatesDto`) for a date;
  - `RateFinder` (`src/Service/CbrRates/RateFinder.php`) — find a single `CbrRateDto` in a snapshot, throws `RateNotFoundException`;
  - `PreviousTradingDayResolver` (`src/Domain/Calendar/PreviousTradingDayResolver.php`) — find the previous date with a snapshot.
- `CachedRatesProvider` (`src/Infrastructure/Cache/CachedRatesProvider.php`) is the single cache layer:
  key `CbrRatesDaily.{Y-m-d}` (requested date), TTL 86400, Redis via Symfony Cache (`cache.adapter.redis`).
  On any cache `Throwable` it logs and falls back to a direct `CbrRatesSupplier` call.
- Cache miss: `CbrRatesSupplier` -> `CbrHttpClient` (scoped client `cbr_rates.client`) -> `XmlRateParser` (Serializer + `CbrRatesDenormalizer`).
- Background warmup: `WarmupRatesCommand` -> `WarmupRatesMessage` -> `async` transport (RabbitMQ) -> `WarmupRatesMessageHandler` -> `RatesProviderInterface` (same cache layer as the API).
- Swagger UI: `/api/doc` (NelmioApiDocBundle, `config/packages/nelmio_api_doc.yaml`).

## Data and validation conventions
- Request date format is strict `Y-m-d` (`CbrRates::RATE_REQUEST_DATE_FORMAT` in `src/Config/CbrRates.php`, constraints in `CbrRateRequestDto`).
- CBR request date format is `d/m/Y` (`CbrRates::RATE_CBR_DATE_FORMAT`); CBR response date `d.m.Y` is parsed in `CbrRatesDenormalizer`.
- Base currency default is `RUR` (`CbrRates::BASE_CURRENCY_CODE_DEFAULT`); `CbrRatesSupplier` appends a synthetic `RUR` rate with value `1.0000`.
- `CbrRateDto` keeps CBR values as normalized dot-decimal strings: `value` (price of `nominal` units) and `vunitRate` (price of one unit).
- Precision: calculations use `RateScale::INTERNAL` (8), output is rounded to `RateScale::DISPLAY` (4) only in `CbrRatesCalculator::property()`; response DTOs do not round.
- Response shape (`CbrRateResponseDto::toArray()`):
  ```json
  {
    "date": "2024-01-10",
    "rate":      { "code": "USD",     "value": 0.0, "valuePrev": 0.0, "diff": 0.0 },
    "baseRate":  { "code": "JPY",     "value": 0.0, "valuePrev": 0.0, "diff": 0.0 },
    "crossRate": { "code": "USD/JPY", "value": 0.0, "valuePrev": 0.0, "diff": 0.0 }
  }
  ```
- API errors are normalized by `src/Exception/ExceptionHandler.php` (listener on `kernel.exception`):
  ```json
  { "error": { "code": "rate_not_found", "message": "Rate not found.", "details": { "field": "msg" } } }
  ```
  `details` is present only for `ValidationException`.
- HTTP status policy (`instanceof` mapping, **not** `getCode()`):
  - `ValidationException` -> `400`
  - `RateNotFoundException` / `PreviousTradingDayNotFoundException` -> `404`
  - `UpstreamUnavailableException` -> `502`
  - `ParseRatesException` / `InvalidExchangeRateException` (bad data from CBR) -> `502`
  - other `NotFoundHttpException` (unknown route) -> `404` `not_found`
  - `MethodNotAllowedHttpException` -> `405` `method_not_allowed`, keeps the `Allow` header
  - any other `HttpExceptionInterface` -> its own status (`http_error` for 4xx, `internal_error` for 5xx)
  - any other `Throwable` -> `500`
  Application exceptions extend Symfony HTTP exceptions, so they must stay above the generic HTTP branches in `match`.
- Messages: 4xx responses carry the exception message (or a fixed text for routing errors);
  5xx responses always carry a fixed generic message, the original exception is only logged. Never expose `getMessage()` of 5xx errors.
- Headers of `HttpExceptionInterface` (e.g. `Allow`) are copied to the JSON response.
- Error codes live in the `ErrorCode` enum (`src/Exception/ErrorCode.php`): `validation_error`, `rate_not_found`, `not_found`,
  `method_not_allowed`, `http_error`, `upstream_unavailable`, `parse_error`, `internal_error`.

## Exception model
Each layer throws only its own category:

| Category               | Class                                                             | Base class                | Thrown by                               |
|------------------------|-------------------------------------------------------------------|---------------------------|-----------------------------------------|
| Validation             | `ValidationException` (`src/Exception/`)                          | `BadRequestHttpException` | `CbrRatesValidator`                     |
| Business not found     | `RateNotFoundException` (`src/Exception/CbrRates/`)               | `NotFoundHttpException`   | `RateFinder`, `CbrRatesCalculator`      |
| Business not found     | `PreviousTradingDayNotFoundException` (`src/Exception/CbrRates/`) | `NotFoundHttpException`   | `PreviousTradingDayResolver`            |
| Upstream / integration | `UpstreamUnavailableException` (`src/Exception/CbrRates/`)        | `RuntimeException`        | `CbrHttpClient`                         |
| Parse                  | `ParseRatesException` (`src/Exception/CbrRates/`)                 | `RuntimeException`        | `XmlRateParser`, `CbrRatesDenormalizer` |

- All of them implement `CbrRatesExceptionInterface`.
- Domain value objects throw `InvalidExchangeRateException` (mapped to `502 parse_error`: invalid data from CBR)
  and `\InvalidArgumentException` from `CurrencyCode` (not mapped, results in `500`) (`src/Domain/Currency/`).
- Legacy classes `CbrProviderException`, `CbrRatesParseException`, `CbrRateNotFoundException`, `RequestValidationException` are unused. Do not use them in new code; prefer deleting them.

## Domain currency model
- `src/Domain/Currency/` contains `ExchangeRate`, `CurrencyCode`, `ExchangeRateValue`, `ExchangeRateDelta`, `RateScale` (arbitrary precision via `brick/math`, internal scale 8, display scale 4).
- Calculation flow: `CbrRatesCalculator` -> `RateFinder` (`CbrRateDto`) -> `CbrRateNormalizer` -> `ExchangeRate`
  -> `ExchangeRateValue::divideBy()` (cross rate) / `minus()` (diff) -> `CbrRatesCalculator::property()` (rounding to display scale).
- Price of one unit = `Value / Nominal` (`ExchangeRateValue::perUnit()`); `VunitRate` is parsed but not used for calculations.
- Never calculate rates with `float`: `float` appears only when a rounded display value is put into `CbrRateResponsePropertyDto`.

## Messaging and integration boundaries
- RabbitMQ DSN: `MESSENGER_TRANSPORT_DSN` (`.env`); transports `async` and `failed` in `config/packages/messenger.yaml` (`failure_transport: failed`, retry 3x with backoff).
- Only `WarmupRatesMessage` is routed (to `async`); there is no sync Messenger path.
- HTTP client `cbr_rates.client` (`config/packages/framework.yaml`): base URI `http://www.cbr.ru`, retries on network errors / 429 / 500.
- Messenger handler logs go to the `messenger` Monolog channel (`config/packages/monolog.yaml`).
- In the `test` env: `async` transport is `in-memory://`, cache adapter is `cache.adapter.filesystem` — tests need neither RabbitMQ nor Redis.

## Developer workflows that matter

Lifecycle: **build -> run -> warmup**.

- **Build**: `make build` (`docker compose build`). `composer`, `app` and `worker` share one build config (`x-php-build` in `docker-compose.yaml`).
- **Dependencies**: `vendor/` is bind-mounted from the host (`./` is mounted into `/var/www/html`, no separate `vendor` mount) so the IDE can see it.
  The one-shot `composer` service runs `composer install` on every `docker compose up`; `app` starts only after it
  exits successfully (`depends_on: condition: service_completed_successfully`). Never run `composer install` from `app` and `worker` concurrently.
  Manual reinstall: `make composer-install` (`docker compose run --rm composer`).
- **Startup order**: `redis`, `rabbitmq` (healthy) + `composer` (exit 0) -> `app` (healthy) -> `nginx`, `worker`.
  `worker` waits for a healthy `app` so that `var/` is already owned by `www-data` and the two processes never build the container cache at the same time.
- **Run stack**: `make up` / `make build-up`.
- **Ports**: only two host ports are published, both configurable via `.env` or the shell environment (shell wins):
  `APP_HTTP_PORT` (nginx, default `8090`) and `RABBITMQ_UI_PORT` (RabbitMQ Management, default `15673`).
  Redis and AMQP are not published; services reach them inside the docker network (`redis:6379`, `rabbitmq:5672`). Do not add fixed host ports.
- **Users and `var/` permissions**: every PHP process that writes to `var/` runs as `www-data`
  (php-fpm workers, `worker` via `user: www-data`, console Make targets via `docker compose exec -u www-data`).
  Only the `app` entrypoint runs as root, to hand `var/` over to `www-data` on startup.
  The host user (`HOST_UID`, exported by the Makefile from `id -u`, default `1000`) gets `rwX` on `var/` via ACL,
  including files created later, so the IDE can manage cache and logs without `sudo`.
  Do not run console commands as root: they create root-owned files in `var/`.
- **Git in containers**: the image marks `/var/www/html` as `safe.directory`, so composer/git work as root
  on the bind-mounted project owned by the host user.
- **App entrypoint** (`docker/php-fpm/docker-entrypoint.sh`): fails fast if `vendor/autoload.php` is missing,
  `mkdir -p var/cache var/log`, `chown -R www-data:www-data var`, `setfacl` for `HOST_UID` on `var/`,
  runs `cache:clear` as `www-data`, then `exec`s `php-fpm`.
- **Worker entrypoint** (`docker/php-fpm/worker-entrypoint.sh`, runs as `www-data`): fails fast if `vendor/autoload.php` is missing,
  runs `messenger:setup-transports`, then `exec`s `messenger:consume async` with `--time-limit=3600 --memory-limit=256M --limit=1000`;
  `restart: always` restarts it.
- **Warmup** (explicit, never on startup): `make warmup` (180 days) or `make warmup-days DAYS=30`,
  or `docker compose exec -u www-data app php bin/console app:cbr:warmup-rates [start-date] --days=N`. Weekends are skipped.
- **Makefile conventions**: console targets use `APP_EXEC = docker compose exec -u www-data app`
  (`warmup`, `warmup-days`, `test`, `messenger-stats`, `failed-show`, `failed-retry`).
  `cs-fix` runs as root because it rewrites source files owned by the host user; `cs-check`, `stan` and `shell` also run as root.
  Nested calls use `$(MAKE)`.
  `test` clears the test container cache first (`APP_DEBUG=false` in `phpunit.xml` means a stale container is never rebuilt).
  PHPUnit stores its cache in `var/cache/phpunit`.
- **Quality checks**: `make full-check` (stan + cs-check + test) or `docker compose exec app composer check`.
  Separately: `make stan` (PHPStan level 8, `phpstan.dist.neon`), `make cs-check` / `make cs-fix` (php-cs-fixer), `make test` (PHPUnit).
- **CI** (`.github/workflows/ci.yml`): code style, PHPStan, PHPUnit and a Docker `smoke` job:
  `docker compose up --build -d --wait`, `/api/doc` responds, an invalid date returns `400` through nginx (no calls to cbr.ru),
  `worker` is running, `var/cache` and `var/log` are owned by `www-data`. On failure the job prints `docker compose logs`.
- **Other Make targets**: `down`, `restart`, `logs-app`, `logs-worker`, `shell`, `ps`,
  `rm-cache` (removes `var/cache/*` from the container as `www-data`; works on hosts without ACL support).

## Project-specific coding/test patterns
- Use `declare(strict_types=1)`, `readonly` classes/DTOs and constructor promotion.
- Contract bindings in `config/services.yaml`:
  - `CbrRatesCalculatorInterface` -> `CbrRatesCalculator`;
  - `CbrRatesSupplierInterface` -> `CbrRatesSupplier`;
  - `RatesProviderInterface` -> `CachedRatesProvider` (used by `CbrRatesCalculator`, `PreviousTradingDayResolver`, `WarmupRatesMessageHandler`).
- `CbrRatesSupplier` implements both `CbrRatesSupplierInterface` and `RatesProviderInterface`; `CachedRatesProvider` injects the concrete
  `CbrRatesSupplier` to avoid a circular alias. Keep the "log and fall back on cache `Throwable`" pattern for new cache decorators.
- `PreviousTradingDayResolver` walks back one day at a time up to `MAX_LOOKBACK_DAYS = 15` and returns the first date for which
  `getDailyByDate()` is non-null. It contains no HTTP, XML or cache logic.
- Async handlers rethrow exceptions to trigger Messenger retry (see `WarmupRatesMessageHandler`).
- Test layout:
  - `tests/Unit/**` — isolated unit tests with mocks/stubs (mirrors `src/` structure);
  - `tests/Integration/**` — e.g. `XmlRateParserIntegrationTest` with the fixture `tests/Integration/fixtures/cbr_rates_sample.xml`;
  - `tests/Functional/**` — `WebTestCase` tests.
- `ExceptionHandler` is covered by `tests/Unit/Exception/ExceptionHandlerTest.php` (all error categories, HTTP status, `error.code`, `details`,
  hidden 5xx messages, `Allow` header for 405, JSON content type); routing errors (404/405) are also covered by the functional test.
- Controller scenarios are covered by `tests/Functional/Controller/CbrControllerFunctionalTest.php`: a mock `CbrRatesCalculatorInterface`
  is injected via `static::getContainer()->set()` (the service is `public: true` in the `when@test` block of `config/services.yaml`); no real requests to cbr.ru.
- New tests must not call external services (cbr.ru, Redis, RabbitMQ).

## Known issues (do not rely on current behaviour)
- `CbrRatesSupplier` never returns `null` (cbr.ru returns the latest snapshot for any date), so `PreviousTradingDayResolver` effectively returns `date - 1`;
  the snapshot `tradingDate` is parsed but not used for resolution or cache keys.
- Future dates are not rejected and return the latest available rates.
- `cbr_rates.client` has `verify_peer: false` and uses plain HTTP.
- OpenAPI docs on `CbrController` use legacy `@OA\` docblock annotations (path without `/api/v1`, wrong date example); NelmioApiDocBundle 5 expects PHP attributes.
