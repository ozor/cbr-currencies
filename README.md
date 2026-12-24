# CBR Currency Rates API

**English** | [Русский](README.ru.md)

[![CI](https://github.com/ozor/cbr-currencies/actions/workflows/ci.yml/badge.svg)](https://github.com/ozor/cbr-currencies/actions/workflows/ci.yml)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000?logo=symfony&logoColor=white)
![PHPStan level 8](https://img.shields.io/badge/PHPStan-level%208-brightgreen)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

REST API for exchange rates and cross rates of the [Central Bank of Russia](https://www.cbr.ru/development/) (CBR):
the rate on a date, the rate from the previous CBR rate set, and the change between them.
Symfony 8.2 / PHP 8.5, Redis cache, asynchronous history warmup with RabbitMQ and Symfony Messenger; the whole stack starts with one command in Docker.

```bash
make build-up
curl http://localhost:8090/api/v1/cbr/rates/2024-01-15/USD/EUR
```

```json
{
  "date": "2024-01-15",
  "ratesDate": "2024-01-13",
  "previousRatesDate": "2024-01-12",
  "rate":      { "code": "USD",     "value": 88.1324, "valuePrev": 88.7818, "diff": -0.6494 },
  "baseRate":  { "code": "EUR",     "value": 96.7517, "valuePrev": 97.5401, "diff": -0.7884 },
  "crossRate": { "code": "USD/EUR", "value": 0.9109,  "valuePrev": 0.9102,  "diff": 0.0007 }
}
```

Swagger UI: `http://localhost:8090/api/doc`. More in [Quick start](#quick-start) and [API](#api).

![Swagger UI](docs/images/swagger-ui.png)

## Key decisions

- **Dates as the CBR understands them.** For any date the CBR returns the rate set *in force* on that date and states the day it took effect.
  A rate set on Friday stays in force until Monday; on holidays the last set applies.
  The previous set is taken for the day before the current set took effect, not for the previous calendar day:
  on Monday 2024-01-15 the change is computed between the sets of 01-13 and 01-12, not between two identical sets (that would give `diff = 0`).
  Both dates are returned in the response (`ratesDate`, `previousRatesDate`).
  Code: [`CbrRatesCalculator`](src/Service/CbrRates/CbrRatesCalculator.php).
- **Rate per one unit of currency.** The CBR quotes some currencies per 10, 100 or more units (JPY per 100);
  the service converts every rate to one unit, otherwise cross rates would be off by orders of magnitude.
  Code: [`ExchangeRateValue::perUnit()`](src/Domain/Currency/ValueObject/ExchangeRateValue.php).
- **Exact decimal arithmetic.** Calculations use [brick/math](https://github.com/brick/math) with no `float`; values are rounded to 4 decimal places only in the response.
  Values are immutable value objects in [`src/Domain/Currency`](src/Domain/Currency).
- **Cache lifetime depends on whether rates are final.** Rates for past dates never change and are kept in Redis for 30 days;
  for today and tomorrow, 15 minutes, so tomorrow's rate shows up soon after the CBR publishes it.
  CBR errors are not cached; if Redis is down, the service calls the CBR directly.
  Code: [`CachedRatesProvider`](src/Infrastructure/Cache/CachedRatesProvider.php).
- **"Today" is Moscow time, via `ClockInterface`.** The allowed date range (from 1992-07-01 to tomorrow) and the cache lifetime
  depend on the current date, so it comes only from [`RatesCalendar`](src/Domain/Calendar/RatesCalendar.php):
  tests set the time explicitly and do not depend on the day they run.
- **Asynchronous warmup.** The `app:cbr:warmup-rates` command only puts one message per day into RabbitMQ;
  a separate worker does the loading. The API works without warmup: on a cache miss the rate is fetched from cbr.ru.
- **One error format.** All errors, including routing 404 and 405, are returned as JSON with a machine-readable `error.code`;
  for `5xx` the client gets a generic message and the details go to the log.
  Code: [`ExceptionHandler`](src/Exception/ExceptionHandler.php), [`ErrorCode`](src/Exception/ErrorCode.php).
- **Documentation that does not go stale.** OpenAPI is described with attributes in the controller,
  and [`ApiDocFunctionalTest`](tests/Functional/Controller/ApiDocFunctionalTest.php) checks the spec against the real API:
  paths, parameters, responses and the list of error codes.
- **Quality.** 100+ tests (unit, integration, functional) with no network calls, PHPStan level 8, php-cs-fixer,
  `composer audit`. CI also starts the whole Docker stack and checks it through nginx.

## Original assignment

- Get CBR exchange rates and cross rates for a date
- PHP as the main language
- Data is loaded from cbr.ru
- Cache the loaded data (Redis)
- Collect data for the previous 180 days with a console command and a message broker (RabbitMQ + Symfony Messenger)

---

## Prerequisites

Docker Engine with the Docker Compose v2 plugin (the `docker compose` command).

<details>
<summary>Installing Docker on Linux (Ubuntu/Debian/Mint)</summary>

```bash
# Install Docker Engine and the Docker Compose plugin
curl -fsSL https://get.docker.com -o get-docker.sh
sudo sh get-docker.sh
sudo usermod -aG docker $USER

# Check
docker --version
docker compose version
```

Log out and back in for the group change to take effect.

</details>

---

## Lifecycle (build / run / warmup)

The project has three explicit stages:

| Stage      | What happens                                                                                         |
|------------|------------------------------------------------------------------------------------------------------|
| **Build**  | Build the PHP Docker image (extensions `amqp`, `bcmath`, `intl`)                                     |
| **Run**    | Install dependencies (`composer` service), start PHP-FPM + Nginx, worker (Messenger consumer), Redis, RabbitMQ |
| **Warmup** | Explicit operation: dispatch messages to RabbitMQ → the worker warms up the Redis cache for the period |

> Warmup **does not run automatically on startup**, by design.
> The API works without a warm cache (data is loaded from cbr.ru on the first request).
> Warmup is a separate step to preload historical data.

Container startup order:

```mermaid
flowchart LR
    redis[(redis)] -- healthy --> app
    rabbitmq[(rabbitmq)] -- healthy --> app
    composer["composer<br/>composer install"] -- exit 0 --> app
    app["app<br/>php-fpm"] -- healthy --> nginx
    app -- healthy --> worker
```

`app` starts when Redis and RabbitMQ are ready and dependencies are installed; `nginx` and `worker` wait until `app` is `healthy`.

---

## Quick start

```bash
# 1. Clone the repository
git clone https://github.com/ozor/cbr-currencies.git
cd cbr-currencies

# 2. Build the images and start the stack
make build-up

# 3. Check that all services are running (composer must exit with code 0)
docker compose ps -a

# 4. Try the API
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD

# 5. (Optional) Warm up the cache for 180 days
make warmup

# 6. Run the tests
make test
```

Or without the Makefile:

```bash
# Build and start
docker compose up --build -d

# Cache warmup (explicit, separate step)
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates --days=180

# Tests
docker compose exec -u www-data app vendor/bin/phpunit
```

### Ports

| Service             | Default port | Variable           |
|---------------------|--------------|--------------------|
| API (nginx)         | `8090`       | `APP_HTTP_PORT`    |
| RabbitMQ Management | `15673`      | `RABBITMQ_UI_PORT` |

Redis and the RabbitMQ AMQP port are not published: services talk over the internal Docker network.

If a port is taken, set another one with an environment variable (it takes precedence over `.env`):

```bash
APP_HTTP_PORT=8091 RABBITMQ_UI_PORT=15674 make build-up
```

### Permissions on `var/` (Linux)

The project directory is mounted into the containers. PHP processes (php-fpm, worker, console commands) run as `www-data`,
so when `app` starts, `var/` is handed over to `www-data`.
Your host user gets access to `var/` through ACL (the uid comes from `id -u` in the Makefile),
so you can delete cache and logs from your IDE without `sudo`.

If you start the stack without the Makefile and your uid is not `1000`, pass it explicitly:

```bash
HOST_UID=$(id -u) docker compose up -d
```

---

## API

| Parameter  | Description                                         | Example      |
|------------|-----------------------------------------------------|--------------|
| `date`     | Rate date (`Y-m-d`), from 1992-07-01 to tomorrow    | `2024-01-15` |
| `code`     | Three-letter currency code                          | `USD`, `EUR` |
| `baseCode` | Base currency (optional, defaults to `RUB`; the legacy code `RUR` is accepted as an alias) | `EUR` |

### GET /api/v1/cbr/rates/{date}/{code}

Rate against the rouble (`RUB`):

```bash
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD
```

### GET /api/v1/cbr/rates/{date}/{code}/{baseCode}

Cross rate:

```bash
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD/EUR
```

### Response examples

**Success** (real CBR rates, `GET /api/v1/cbr/rates/2024-01-15/USD/EUR`):

```json
{
  "date": "2024-01-15",
  "ratesDate": "2024-01-13",
  "previousRatesDate": "2024-01-12",
  "rate": {
    "code": "USD",
    "value": 88.1324,
    "valuePrev": 88.7818,
    "diff": -0.6494
  },
  "baseRate": {
    "code": "EUR",
    "value": 96.7517,
    "valuePrev": 97.5401,
    "diff": -0.7884
  },
  "crossRate": {
    "code": "USD/EUR",
    "value": 0.9109,
    "valuePrev": 0.9102,
    "diff": 0.0007
  }
}
```

- `date` is the requested date; `ratesDate` is the date from which the CBR rate set used for `value` is in force;
  `previousRatesDate` is the same for `valuePrev`. For any date the CBR returns the set in force on it: a rate set on Friday
  is in force from Saturday to Monday, and on holidays the last set applies. So for Monday 2024-01-15
  `ratesDate` = 2024-01-13 and `previousRatesDate` = 2024-01-12, and for 2024-01-10 the previous set is from 2023-12-30;
- the CBR publishes tomorrow's rate during the day: until then, a request for tomorrow returns the current set, which shows in `ratesDate`;
- `rate` and `baseRate` are the price of **one unit** of the currency in rubles in the current and previous rate sets.
  The CBR quotes some currencies per 10, 100 or more units (for example, JPY per 100); the service converts them to one unit;
- `crossRate` is the price of one unit of `code` in units of `baseCode`;
- calculations use exact decimal arithmetic (brick/math); values are rounded to 4 decimal places only in the response.
  `diff` is computed from unrounded values, so it may differ from `value − valuePrev` by 0.0001.

**Error:**

```json
{
  "error": {
    "code": "validation_error",
    "message": "Request validation error",
    "details": {
      "date": "Wrong date format."
    }
  }
}
```

| HTTP | `error.code`           | When                                     |
|------|------------------------|------------------------------------------|
| 400  | `validation_error`     | Invalid date, date out of range (1992-07-01 to tomorrow) or invalid currency code (`details`) |
| 404  | `rate_not_found`       | The CBR has no rate for the currency or no rate set for the date (the message names them) |
| 404  | `not_found`            | Unknown route                            |
| 405  | `method_not_allowed`   | Unsupported HTTP method (`Allow` header) |
| 4xx  | `http_error`           | Other client errors                      |
| 502  | `upstream_unavailable` | cbr.ru is unavailable                    |
| 502  | `parse_error`          | The cbr.ru response could not be parsed  |
| 500  | `internal_error`       | Other errors                             |

For `5xx` errors the client gets only a generic message; the details are logged.

### API documentation (OpenAPI)

- Swagger UI: `http://localhost:8090/api/doc`
- OpenAPI spec in JSON: `http://localhost:8090/api/doc.json`

NelmioApiDocBundle builds the description from `OpenApi\Attributes` attributes in `CbrController`; shared schemas
(`RatesResponse`, `RateValues`, `Error`) are in `config/packages/nelmio_api_doc.yaml`.
`ApiDocFunctionalTest` checks that the spec matches the real API (paths, parameters, responses, error codes).

---

## Historical data warmup

Warmup dispatches messages to RabbitMQ (one per calendar day, weekends included) without waiting for them to be processed.
The period ends on `start-date` (today in Moscow time by default) and goes `--days` back.
The worker takes messages from the queue and warms up the Redis cache asynchronously.

```bash
# Warmup for 180 days (as in the assignment)
make warmup
# or
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates --days=180

# Warmup for any number of days
make warmup-days DAYS=30

# Warmup for 10 days up to a given date (2023-12-23 … 2024-01-01)
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates 2024-01-01 --days=10
```

You can follow the progress in the worker logs:

```bash
make logs-worker
```

---

## Tests

```bash
make test
# or
docker compose exec -u www-data app vendor/bin/phpunit
```

Tests do not call external services: in the `test` environment Messenger uses `in-memory://` and the cache uses the filesystem.

---

## Code quality

```bash
# All checks at once (static analysis + code style + tests)
make full-check

# One by one
make stan       # PHPStan, level 8
make cs-check   # code style check (php-cs-fixer, dry-run)
make cs-fix     # fix code style
make test       # PHPUnit
make audit      # composer audit: known vulnerabilities in dependencies
```

CI (GitHub Actions) runs code style, PHPStan, PHPUnit, `composer audit` and a smoke test of the Docker stack
(`docker compose up --wait` + requests through nginx, the worker and its connection to RabbitMQ, `var/` permissions).

---

## Monitoring and operations

```bash
make ps               # container status
make logs-app         # app logs
make logs-worker      # worker logs
make shell            # bash in the app container
make messenger-stats  # Messenger queue stats
make failed-show      # failed messages
make failed-retry     # retry failed messages
make composer-install # reinstall dependencies (docker compose run --rm composer)
make rm-cache         # clear var/cache from inside the container (if you cannot delete it on the host)
make restart          # restart the stack
make down             # stop
```

### RabbitMQ Management UI

`http://localhost:15673` (port: `RABBITMQ_UI_PORT`; login/password from `.env`: `RABBITMQ_DEFAULT_USER` / `RABBITMQ_DEFAULT_PASS`)

---

## Environment variables

Defaults are set in `.env` (Docker Compose also uses it to substitute variables in `docker-compose.yaml`).

| Variable                  | Description                                     |
|---------------------------|-------------------------------------------------|
| `APP_HTTP_PORT`           | API port on the host (default `8090`)           |
| `RABBITMQ_UI_PORT`        | RabbitMQ UI port on the host (default `15673`)  |
| `REDIS_DSN`               | Redis DSN                                       |
| `MESSENGER_TRANSPORT_DSN` | RabbitMQ (AMQP) DSN                             |
| `RABBITMQ_DEFAULT_USER`   | RabbitMQ login                                  |
| `RABBITMQ_DEFAULT_PASS`   | RabbitMQ password                               |
| `RABBITMQ_ERLANG_COOKIE`  | RabbitMQ Erlang cookie                          |

---

## Project structure

```
├── Makefile                      # Operational commands
├── docker-compose.yaml           # Container orchestration
├── .github/workflows/ci.yml      # CI: code style, PHPStan, PHPUnit, composer audit, smoke test
├── docker/
│   ├── nginx/conf.d/             # Nginx configuration
│   └── php-fpm/
│       ├── Dockerfile            # PHP-FPM image
│       ├── docker-entrypoint.sh  # App: vendor check, var/ permissions, cache:clear, php-fpm
│       └── worker-entrypoint.sh  # Worker: vendor check, setup-transports, consume
├── config/
│   ├── packages/
│   │   ├── messenger.yaml        # RabbitMQ / in-memory (test) transports
│   │   ├── cache.yaml            # Redis cache
│   │   └── framework.yaml        # CBR HTTP client with retry
│   └── services.yaml             # DI: interface bindings
├── src/
│   ├── Command/                  # app:cbr:warmup-rates
│   ├── Controller/               # GET /api/v1/cbr/rates/...
│   ├── Service/CbrRates/         # Calculator, cbr.ru HTTP client, XML parser, rate lookup
│   ├── Infrastructure/Cache/     # CachedRatesProvider (Redis)
│   ├── Domain/
│   │   ├── Calendar/             # RatesCalendar: Moscow "today", allowed dates, final rates
│   │   └── Currency/             # Rate value objects (brick/math)
│   ├── Messenger/                # WarmupRatesMessage + handler
│   ├── Validator/                # Request validation
│   ├── Dto/                      # Request, response and cbr.ru data DTOs
│   └── Exception/                # Exception hierarchy + ExceptionHandler
└── tests/
    ├── Unit/                     # Unit tests
    ├── Integration/              # XML parsing on a fixture
    └── Functional/               # WebTestCase: API and OpenAPI spec
```

---

## Architecture

```
GET /api/v1/cbr/rates/{date}/{code}/{baseCode?}
        │
        ▼
  CbrController
        │
        ▼
  CbrRatesValidator  ──── ValidationException (400): format, currency code, date range (RatesCalendar)
        │
        ▼
  CbrRatesCalculator: set for the date + previous set (tradingDate − 1 day)
        │  ├── no set for the date ────────────── RateNotFoundException (404)
        │  └── RateFinder ─────────────────────── RateNotFoundException (404)
        │
        ▼
  CachedRatesProvider (Redis; past dates — 30 days, today and tomorrow — 15 minutes)
        │  cache miss ──▶ CbrRatesSupplier
        │                      │── CbrHttpClient ─── UpstreamUnavailableException (502)
        │                      └── XmlRateParser ─── ParseRatesException (502)
        ▼
  CbrRatesDto (snapshot)

Async warmup:
  WarmupRatesCommand (app:cbr:warmup-rates --days=N)
        │ dispatch WarmupRatesMessage per calendar day
        ▼
  RabbitMQ (async transport)
        ▼
  WarmupRatesMessageHandler → CachedRatesProvider::getDailyByDate() → Redis
```

---

## Tech stack

| Technology         | Version                        | Role                     |
|--------------------|--------------------------------|--------------------------|
| PHP                | 8.5                            | Main language            |
| Symfony            | 8.2                            | Web framework            |
| Symfony Messenger  | 8.2                            | Async pipeline           |
| brick/math         | 0.18                           | Exact decimal arithmetic |
| RabbitMQ           | 4.4 (`4.4-management` image)   | Message broker           |
| Redis              | 8.12                           | CBR rates cache          |
| Nginx              | 1.30                           | Web server               |
| NelmioApiDocBundle | 5 (swagger-php 7)              | OpenAPI, Swagger UI      |
| PHPUnit            | 10.5                           | Testing                  |
| PHPStan            | 2 (level 8)                    | Static analysis          |
| PHP CS Fixer       | 3                              | Code style               |

---

## License

[MIT](LICENSE)
