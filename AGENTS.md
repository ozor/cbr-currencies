# AGENTS Guide (cbr-currencies)

## Scope and source of truth
- Single Symfony 8.2 / PHP 8.5 application in the repository root (`src/`, `config/`, `tests/`, `docker/`).
- When docs conflict, trust runtime config/code first: `config/packages/*.yaml`, `config/routes/*.yaml`, `config/services.yaml`, `src/**`, `docker-compose.yaml`.
- Keep this file in sync with the code: if you change a class name, path, Docker setup or Make target mentioned here, update this file in the same commit.

## Big picture architecture
- HTTP entrypoints in `src/Controller/CbrController.php`: `GET /api/v1/cbr/rates/{date}/{code}` (action `rate`, route `app_currency`)
  and `GET /api/v1/cbr/rates/{date}/{code}/{baseCode}` (action `crossRate`, route `app_currency_with_base`)
  (the `/api/v1` prefix comes from `config/routes/attributes.yaml`, the controller itself is mapped to `/cbr`).
- API flow: controller -> `CbrRatesValidator` -> `CbrRatesCalculator` -> `CachedRatesProvider` -> `CbrRatesSupplier` -> cbr.ru.
- Responsibilities:
  - `RatesProviderInterface` — fetch a daily snapshot (`CbrRatesDto`) for a date;
  - `RateFinder` (`src/Service/CbrRates/RateFinder.php`) — find a single `CbrRateDto` in a snapshot (the rouble is synthetic, see below);
    a missing currency throws `RateNotFoundException` naming the code and the rates date, logged as `info` (a client error, not a failure);
  - `RatesCalendar` (`src/Domain/Calendar/RatesCalendar.php`) — "today" in the CBR time zone (`Europe/Moscow`, via `Psr\Clock\ClockInterface`),
    the available date range (`1992-07-01` … tomorrow) and whether the rates for a date are final (date before today).
- CBR semantics the code relies on (checked against real cbr.ru answers):
  - for any date cbr.ru returns the set **in force** on it; `ValCurs/@Date` (`CbrRatesDto::tradingDate`) is the date the set took effect.
    The rates set on Friday are in force from Saturday, so Saturday has its own set and Sunday/Monday reuse it; holidays reuse the last set;
  - the previous set is `getDailyByDate(tradingDate - 1 day)` (`CbrRatesCalculator`): no own calendar of weekends or holidays;
  - for dates without rates (before 1992-07-01, far future) cbr.ru returns an empty `ValCurs`: `CbrRatesSupplier` returns `null`,
    the calculator throws `RateNotFoundException` (404). "Error in parameters" (no date) is a `ParseRatesException` (502).
- `CachedRatesProvider` (`src/Infrastructure/Cache/CachedRatesProvider.php`) is the single cache layer:
  key `CbrRatesDaily.{Y-m-d}` (requested date), Redis via Symfony Cache (`cache.adapter.redis`).
  TTL: `FINAL_RATES_TTL` (30 days) for dates before today, `FRESH_RATES_TTL` (15 min) for today and tomorrow (CBR publishes tomorrow's set during the day).
  CBR errors (`CbrRatesExceptionInterface`) are rethrown; on any other `Throwable` it logs and falls back to a direct `CbrRatesSupplier` call.
- Cache miss: `CbrRatesSupplier` -> `CbrHttpClient` (scoped client `cbr_rates.client`) -> `XmlRateParser` (Serializer + `CbrRatesDenormalizer`).
- Background warmup: `WarmupRatesCommand` -> `WarmupRatesMessage` -> `async` transport (RabbitMQ) -> `WarmupRatesMessageHandler` -> `RatesProviderInterface` (same cache layer as the API).
- API docs (NelmioApiDocBundle 5, swagger-php 7): Swagger UI `/api/doc`, JSON spec `/api/doc.json`; only `^/api/v1/` routes are documented.
  - Only PHP attributes (`OpenApi\Attributes as OA`) are supported; docblock `@OA\` annotations are not read.
  - `CbrController` has two actions (`rate`, `crossRate`), one per route, so that each path documents exactly its own path parameters.
    Shared path parameters (`date`, `code`) and error responses are class attributes; Nelmio applies them to every route of the controller.
  - Reusable schemas `RatesResponse`, `RateValues`, `Error` (with the `ErrorCode` enum values) live in `config/packages/nelmio_api_doc.yaml`.
    When `CbrRateResponseDto::toArray()` or `ErrorCode` changes, update them: `tests/Functional/Controller/ApiDocFunctionalTest.php` checks
    paths, parameters, responses, required response fields and that the error code enum matches `ErrorCode::cases()`.

## Data and validation conventions
- Request date format is strict `Y-m-d` (`CbrRates::RATE_REQUEST_DATE_FORMAT` in `src/Config/CbrRates.php`, constraints in `CbrRateRequestDto`).
- Date range `1992-07-01` … tomorrow (Moscow time) is checked in `CbrRatesValidator` via `RatesCalendar` (depends on the current date,
  so it is not a static constraint); out of range -> `400` with `details.date`.
- CBR request date format is `d/m/Y` (`CbrRates::RATE_CBR_DATE_FORMAT`); CBR response date `d.m.Y` is parsed in `CbrRatesDenormalizer` (`!d.m.Y`: midnight, no time of day).
- Base currency default is `RUB` (`CbrRates::BASE_CURRENCY_CODE_DEFAULT`); the legacy code `RUR` (`CbrRates::LEGACY_BASE_CURRENCY_CODE`)
  is an alias. CBR data has no rouble: `RateFinder` returns a synthetic `RUB` rate `1.0000` for both codes,
  so snapshots (and the cache) hold only CBR data and the response always shows `RUB`.
- `CbrRateDto` keeps CBR values as normalized dot-decimal strings: `value` (price of `nominal` units) and `vunitRate` (price of one unit).
- Precision: calculations use `RateScale::INTERNAL` (8), output is rounded to `RateScale::DISPLAY` (4) only in `CbrRatesCalculator::property()`; response DTOs do not round.
- Response shape (`CbrRateResponseDto::toArray()`):
  ```json
  {
    "date": "2024-01-15",
    "ratesDate": "2024-01-13",
    "previousRatesDate": "2024-01-12",
    "rate":      { "code": "USD",     "value": 0.0, "valuePrev": 0.0, "diff": 0.0 },
    "baseRate":  { "code": "JPY",     "value": 0.0, "valuePrev": 0.0, "diff": 0.0 },
    "crossRate": { "code": "USD/JPY", "value": 0.0, "valuePrev": 0.0, "diff": 0.0 }
  }
  ```
  `date` is the requested date, `ratesDate` — the date the CBR set used for `value` took effect,
  `previousRatesDate` — the same for `valuePrev`. Keep `date` as the requested date: it is part of the public contract.
- API errors are normalized by `src/Exception/ExceptionHandler.php` (listener on `kernel.exception`):
  ```json
  { "error": { "code": "rate_not_found", "message": "CBR has no rate for XYZ (rates in force from 2024-01-13).", "details": { "field": "msg" } } }
  ```
  `details` is present only for `ValidationException`.
- HTTP status policy (`instanceof` mapping, **not** `getCode()`):
  - `ValidationException` -> `400`
  - `RateNotFoundException` -> `404`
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
| Upstream / integration | `UpstreamUnavailableException` (`src/Exception/CbrRates/`)        | `RuntimeException`        | `CbrHttpClient`                         |
| Parse                  | `ParseRatesException` (`src/Exception/CbrRates/`)                 | `RuntimeException`        | `XmlRateParser`, `CbrRatesDenormalizer` |

- All of them implement `CbrRatesExceptionInterface`.
- Domain value objects throw `InvalidExchangeRateException` (mapped to `502 parse_error`: invalid data from CBR)
  and `\InvalidArgumentException` from `CurrencyCode` (not mapped, results in `500`) (`src/Domain/Currency/`).

## Domain currency model
- `src/Domain/Currency/` contains `ExchangeRate`, `CurrencyCode`, `ExchangeRateValue`, `ExchangeRateDelta`, `RateScale` (arbitrary precision via `brick/math`, internal scale 8, display scale 4).
- Calculation flow: `CbrRatesCalculator` -> `RateFinder` (`CbrRateDto`) -> `CbrRateNormalizer` -> `ExchangeRate`
  -> `ExchangeRateValue::divideBy()` (cross rate) / `minus()` (diff) -> `CbrRatesCalculator::property()` (rounding to display scale).
- Price of one unit = `Value / Nominal` (`ExchangeRateValue::perUnit()`); `VunitRate` is parsed but not used for calculations.
- Never calculate rates with `float`: `float` appears only when a rounded display value is put into `CbrRateResponsePropertyDto`.

## Messaging and integration boundaries
- RabbitMQ DSN: `MESSENGER_TRANSPORT_DSN` (`.env`); transports `async` and `failed` in `config/packages/messenger.yaml` (`failure_transport: failed`, retry 3x with backoff).
- Only `WarmupRatesMessage` is routed (to `async`); there is no sync Messenger path.
- HTTP client `cbr_rates.client` (`config/packages/framework.yaml`): base URI `https://www.cbr.ru` (TLS verified), retries GET on network errors / 429 / 500 / 502 / 503 / 504.
- Messenger handler logs go to the `messenger` Monolog channel (`config/packages/monolog.yaml`).
- In the `test` env: `async` transport is `in-memory://`, cache adapter is `cache.adapter.filesystem` — tests need neither RabbitMQ nor Redis.

## Developer workflows that matter

Lifecycle: **build -> run -> warmup**.

- **Build**: `make build` (`docker compose build`). `composer`, `app` and `worker` share one build config (`x-php-build` in `docker-compose.yaml`).
  The image holds only PHP, its extensions, Composer (pinned `composer/composer:2.11-bin`) and the entrypoints:
  sources and `vendor/` are never copied into it (see **Dependencies**).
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
- **Docker images** are pinned to versions (`nginx:1.30`, `redis:8.12`, `rabbitmq:4.4-management`, `php:8.5-fpm`, `composer/composer:2.11-bin`); do not use `latest`.
- **PHPUnit config** is `phpunit.xml.dist` (committed); `phpunit.xml` is git-ignored for local overrides.
- **Git in containers**: the image marks `/var/www/html` as `safe.directory`, so composer/git work as root
  on the bind-mounted project owned by the host user.
- **App entrypoint** (`docker/php-fpm/docker-entrypoint.sh`): fails fast if `vendor/autoload.php` is missing,
  `mkdir -p var/cache var/log`, `chown -R www-data:www-data var`, `setfacl` for `HOST_UID` on `var/`,
  runs `cache:clear` as `www-data`, then `exec`s `php-fpm`.
- **Worker entrypoint** (`docker/php-fpm/worker-entrypoint.sh`, runs as `www-data`): fails fast if `vendor/autoload.php` is missing,
  runs `messenger:setup-transports`, then `exec`s `messenger:consume async` with `--time-limit=3600 --memory-limit=256M --limit=1000`;
  `restart: always` restarts it.
- **Warmup** (explicit, never on startup): `make warmup` (180 days) or `make warmup-days DAYS=30`,
  or `docker compose exec -u www-data app php bin/console app:cbr:warmup-rates [start-date] --days=N`. Every calendar day is warmed (weekends included).
  The period ends on `start-date` (`Y-m-d`, today via `RatesCalendar` by default) and goes back `N` days;
  an invalid or out-of-range `start-date` or a non-positive `--days` fails the command without dispatching anything.
- **Makefile conventions**: comments are bilingual, English line first, Russian line right below it; keep both when editing.
  Console targets use `APP_EXEC = docker compose exec -u www-data app`
  (`warmup`, `warmup-days`, `test`, `messenger-stats`, `failed-show`, `failed-retry`).
  `cs-fix` runs as root because it rewrites source files owned by the host user; `cs-check`, `stan` and `shell` also run as root.
  Nested calls use `$(MAKE)`.
  `test` clears the test container cache first (`APP_DEBUG=false` in `phpunit.xml.dist` means a stale container is never rebuilt).
  PHPUnit stores its cache in `var/cache/phpunit`.
- **Quality checks**: `make full-check` (stan + cs-check + test) or `docker compose exec app composer check`.
  Separately: `make stan` (PHPStan level 8, `phpstan.dist.neon`), `make cs-check` / `make cs-fix` (php-cs-fixer), `make test` (PHPUnit).
- **Dependency audit**: `make audit` (`composer audit --locked`, also a CI job). Ignored advisories live in `composer.json`
  (`config.audit.ignore`) with the reason as the value; add a new one only with a concrete reason why it does not affect the app.
- **Symfony version** is set by `extra.symfony.require` in `composer.json` (Flex limits all `symfony/*` packages to it);
  to upgrade, change it and run `composer update "symfony/*" --with-all-dependencies`.
- **CI** (`.github/workflows/ci.yml`) runs on pull requests, on pushes to `master` and manually (`workflow_dispatch`);
  a new push to a pull request cancels its outdated run. `master` is protected by a ruleset: changes only via pull requests
  merged with a merge commit, all CI jobs must pass. Jobs: code style, PHPStan, PHPUnit, `composer audit` and a Docker `smoke` job:
  `docker compose up --build -d --wait`, `/api/doc` responds, an invalid date returns `400` through nginx (no calls to cbr.ru),
  `worker` is running and not restarting, `messenger:stats` reaches RabbitMQ, `var/cache` and `var/log` are owned by `www-data`.
  On failure the job prints `docker compose logs`.
- **RabbitMQ data** (`rabbitmq-data` volume) is disposable: queues hold only warmup messages. RabbitMQ supports in-place upgrades
  only between adjacent series (e.g. 3.13 -> 4.2 -> 4.4), so after a major image upgrade recreate the volume
  (`docker compose down` + `docker volume rm <project>_rabbitmq-data`) instead of migrating it.
  Messenger queues are durable classic queues; keep them so (transient non-exclusive queues and global QoS are denied by default since 4.3).
- **README** exists in two languages: `README.md` (English, main) and `README.ru.md` (Russian).
  Keep them in sync: any change to one goes to the other in the same commit.
- **Other Make targets**: `down`, `restart`, `logs-app`, `logs-worker`, `shell`, `ps`,
  `rm-cache` (removes `var/cache/*` from the container as `www-data`; works on hosts without ACL support).

## Project-specific coding/test patterns
- Code, comments, logs and console output are in English (the only Russian texts are `README.ru.md` and the Russian lines of the `Makefile`).
- Every PHP file starts with `declare(strict_types=1)` (enforced by the php-cs-fixer rule `declare_strict_types`).
- Classes are `final` (and `readonly` where possible), with constructor promotion. Exceptions: `Kernel` (Symfony convention)
  and `CbrHttpClient`, `XmlRateParser` (mocked in unit tests).
- Contract bindings in `config/services.yaml`:
  - `CbrRatesCalculatorInterface` -> `CbrRatesCalculator`;
  - `RatesProviderInterface` -> `CachedRatesProvider` (used by `CbrRatesCalculator`, `WarmupRatesMessageHandler`).
- `CbrRatesSupplier` also implements `RatesProviderInterface`; `CachedRatesProvider` injects the concrete
  `CbrRatesSupplier` to avoid a circular alias. Keep the "log and fall back on cache `Throwable`" pattern for new cache decorators
  (but rethrow `CbrRatesExceptionInterface`: CBR errors are not cache errors).
- Code that depends on the current date takes `RatesCalendar` (or `Psr\Clock\ClockInterface`); never call `new \DateTimeImmutable('now')` there.
  Tests use `Symfony\Component\Clock\MockClock`.
- Async handlers rethrow exceptions to trigger Messenger retry (see `WarmupRatesMessageHandler`).
- Test layout:
  - `tests/Unit/**` — isolated unit tests with mocks/stubs (mirrors `src/` structure);
  - `tests/Integration/**` — e.g. `XmlRateParserIntegrationTest` with the fixture `tests/Integration/fixtures/cbr_rates_sample.xml`;
  - `tests/Functional/**` — `WebTestCase` tests (`CbrControllerFunctionalTest` for the API, `ApiDocFunctionalTest` for the OpenAPI spec).
- `ExceptionHandler` is covered by `tests/Unit/Exception/ExceptionHandlerTest.php` (all error categories, HTTP status, `error.code`, `details`,
  hidden 5xx messages, `Allow` header for 405, JSON content type); routing errors (404/405) are also covered by the functional test.
- Controller scenarios are covered by `tests/Functional/Controller/CbrControllerFunctionalTest.php`: a mock `CbrRatesCalculatorInterface`
  is injected via `static::getContainer()->set()` (the service is `public: true` in the `when@test` block of `config/services.yaml`); no real requests to cbr.ru.
- New tests must not call external services (cbr.ru, Redis, RabbitMQ).
