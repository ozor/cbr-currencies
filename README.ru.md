# CBR Currency Rates API

[English](README.md) | **Русский**

[![CI](https://github.com/ozor/cbr-currencies/actions/workflows/ci.yml/badge.svg)](https://github.com/ozor/cbr-currencies/actions/workflows/ci.yml)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![Symfony 8.2](https://img.shields.io/badge/Symfony-8.2-000000?logo=symfony&logoColor=white)
![PHPStan level 8](https://img.shields.io/badge/PHPStan-level%208-brightgreen)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

REST API курсов валют и кросс-курсов [Центрального банка России](https://www.cbr.ru/development/):
курс на дату, курс по предыдущему набору ЦБ и изменение между ними.
Symfony 8.2 / PHP 8.5, кеш в Redis, асинхронный прогрев истории через RabbitMQ и Symfony Messenger, всё запускается одной командой в Docker.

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

Swagger UI: `http://localhost:8090/api/doc`. Подробнее — в разделах [Быстрый старт](#быстрый-старт) и [API](#api).

![Swagger UI](docs/images/swagger-ui.png)

## Ключевые решения

- **Даты — так, как их понимает ЦБ.** На любую дату ЦБ отдаёт набор курсов, *действующий* на неё, и указывает, с какого дня он действует.
  Курс, установленный в пятницу, действует до понедельника, а в праздники — последний установленный.
  Предыдущий набор берётся на день раньше начала текущего, а не на вчерашнюю календарную дату:
  в понедельник 15.01.2024 изменение считается между наборами от 13.01 и 12.01, а не между двумя одинаковыми (было бы `diff = 0`).
  Обе даты возвращаются в ответе (`ratesDate`, `previousRatesDate`).
  Код: [`CbrRatesCalculator`](src/Service/CbrRates/CbrRatesCalculator.php).
- **Курс за одну единицу валюты.** ЦБ публикует часть валют за 10, 100 и более единиц (JPY — за 100);
  сервис приводит все курсы к одной единице, иначе кросс-курсы были бы неверны в разы.
  Код: [`ExchangeRateValue::perUnit()`](src/Domain/Currency/ValueObject/ExchangeRateValue.php).
- **Точная десятичная арифметика.** Расчёты на [brick/math](https://github.com/brick/math) без `float`, округление до 4 знаков — только при выдаче.
  Значения — неизменяемые value objects в [`src/Domain/Currency`](src/Domain/Currency).
- **Кеш по окончательности курса.** Курсы на прошедшие даты не меняются и хранятся в Redis 30 дней;
  на сегодня и завтра — 15 минут, чтобы курс на завтра появился вскоре после публикации.
  Ошибки ЦБ не кешируются; если недоступен Redis, сервис идёт напрямую в ЦБ.
  Код: [`CachedRatesProvider`](src/Infrastructure/Cache/CachedRatesProvider.php).
- **«Сегодня» — по Москве и через `ClockInterface`.** Допустимый диапазон дат (с 1992-07-01 до завтра) и срок жизни кеша
  зависят от текущей даты, поэтому она берётся только из [`RatesCalendar`](src/Domain/Calendar/RatesCalendar.php):
  тесты задают время явно и не зависят от дня запуска.
- **Асинхронный прогрев.** Команда `app:cbr:warmup-rates` только ставит в RabbitMQ по сообщению на каждый день,
  загрузку выполняет отдельный worker. API работает и без прогрева: при промахе кеша курс загружается с cbr.ru.
- **Единый формат ошибок.** Все ошибки, включая 404 и 405 маршрутизации, отдаются как JSON с машиночитаемым `error.code`;
  для `5xx` клиент получает общее сообщение, подробности пишутся в лог.
  Код: [`ExceptionHandler`](src/Exception/ExceptionHandler.php), [`ErrorCode`](src/Exception/ErrorCode.php).
- **Документация, которая не устаревает.** OpenAPI описан атрибутами в контроллере,
  а [`ApiDocFunctionalTest`](tests/Functional/Controller/ApiDocFunctionalTest.php) сверяет спецификацию с реальным API:
  пути, параметры, ответы и список кодов ошибок.
- **Качество.** 100+ тестов (unit, integration, functional) без обращений к сети, PHPStan level 8, php-cs-fixer,
  `composer audit`. В CI, кроме этого, поднимается весь Docker-стек и проверяется через nginx.

## Исходное задание

- Получение курсов и кросс-курсов ЦБ РФ на дату
- PHP в качестве основного языка программирования
- Данные загружаются с cbr.ru
- Кеширование полученных данных (Redis)
- Сбор данных за 180 предыдущих дней через консольную команду и брокер сообщений (RabbitMQ + Symfony Messenger)

---

## Предварительные требования

Docker Engine с плагином Docker Compose v2 (команда `docker compose`).

<details>
<summary>Установка Docker на Linux (Ubuntu/Debian/Mint)</summary>

```bash
# Установка Docker Engine и плагина Docker Compose
curl -fsSL https://get.docker.com -o get-docker.sh
sudo sh get-docker.sh
sudo usermod -aG docker $USER

# Проверка
docker --version
docker compose version
```

Перезайдите в систему для применения изменений группы.

</details>

---

## Lifecycle (build / run / warmup)

Проект разделён на три явных этапа:

| Этап       | Что происходит                                                                                       |
|------------|------------------------------------------------------------------------------------------------------|
| **Build**  | Сборка Docker-образа PHP (расширения `amqp`, `bcmath`, `intl`)                                       |
| **Run**    | Установка зависимостей (сервис `composer`), запуск PHP-FPM + Nginx, worker (Messenger consumer), Redis, RabbitMQ |
| **Warmup** | Явная операция: диспатч сообщений в RabbitMQ → worker прогревает Redis-кеш за нужный период          |

> Warmup **не запускается автоматически при старте** — это намеренное решение.
> API работает и без прогретого кеша (данные загружаются с cbr.ru при первом запросе).
> Warmup — отдельный шаг для предзагрузки исторических данных.

Порядок старта контейнеров:

```mermaid
flowchart LR
    redis[(redis)] -- healthy --> app
    rabbitmq[(rabbitmq)] -- healthy --> app
    composer["composer<br/>composer install"] -- exit 0 --> app
    app["app<br/>php-fpm"] -- healthy --> nginx
    app -- healthy --> worker
```

`app` стартует, когда Redis и RabbitMQ готовы, а зависимости установлены; `nginx` и `worker` ждут, пока `app` станет `healthy`.

---

## Быстрый старт

```bash
# 1. Клонировать репозиторий
git clone https://github.com/ozor/cbr-currencies.git
cd cbr-currencies

# 2. Собрать образы и поднять стек
make build-up

# 3. Убедиться, что все сервисы запущены (composer должен завершиться с кодом 0)
docker compose ps -a

# 4. Проверить API
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD

# 5. (Опционально) Прогреть кеш за 180 дней
make warmup

# 6. Запустить тесты
make test
```

Или без Makefile:

```bash
# Сборка и запуск
docker compose up --build -d

# Прогрев кеша (явно, отдельным шагом)
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates --days=180

# Тесты
docker compose exec -u www-data app vendor/bin/phpunit
```

### Порты

| Сервис              | Порт по умолчанию | Переменная         |
|---------------------|-------------------|--------------------|
| API (nginx)         | `8090`            | `APP_HTTP_PORT`    |
| RabbitMQ Management | `15673`           | `RABBITMQ_UI_PORT` |

Redis и AMQP-порт RabbitMQ наружу не публикуются: сервисы общаются по внутренней сети Docker.

Если порт занят, задайте другой через переменную окружения (она имеет приоритет над `.env`):

```bash
APP_HTTP_PORT=8091 RABBITMQ_UI_PORT=15674 make build-up
```

### Права на `var/` (Linux)

Каталог проекта монтируется в контейнеры. PHP-процессы (php-fpm, worker, консольные команды) работают от `www-data`,
поэтому при старте `app` каталог `var/` передаётся пользователю `www-data`.
Вашему пользователю на хосте выдаются права на `var/` через ACL (uid берётся из `id -u` в Makefile),
поэтому кеш и логи можно удалять из IDE без `sudo`.

Если запускаете стек без Makefile и ваш uid не `1000`, передайте его явно:

```bash
HOST_UID=$(id -u) docker compose up -d
```

---

## API

| Параметр   | Описание                                           | Пример       |
|------------|----------------------------------------------------|--------------|
| `date`     | Дата курса (`Y-m-d`), с 1992-07-01 до завтра       | `2024-01-15` |
| `code`     | Трёхбуквенный код валюты                           | `USD`, `EUR` |
| `baseCode` | Базовая валюта (необязательно, по умолчанию `RUB`; устаревший код `RUR` принимается как синоним) | `EUR` |

### GET /api/v1/cbr/rates/{date}/{code}

Курс валюты к рублю (`RUB`):

```bash
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD
```

### GET /api/v1/cbr/rates/{date}/{code}/{baseCode}

Кросс-курс:

```bash
curl http://localhost:8090/api/v1/cbr/rates/2024-01-10/USD/EUR
```

### Примеры ответов

**Успешный ответ** (реальные курсы ЦБ, `GET /api/v1/cbr/rates/2024-01-15/USD/EUR`):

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

- `date` — запрошенная дата; `ratesDate` — дата, с которой действует набор курсов ЦБ, использованный для `value`;
  `previousRatesDate` — то же для `valuePrev`. ЦБ на любую дату отдаёт действующий на неё набор: курс, установленный в пятницу,
  действует с субботы по понедельник, а в праздники — последний установленный. Поэтому для понедельника 2024-01-15
  `ratesDate` = 2024-01-13, `previousRatesDate` = 2024-01-12, а для 2024-01-10 предыдущий набор — от 2023-12-30;
- курс на завтра ЦБ публикует днём: до публикации на завтрашнюю дату вернётся текущий набор, это видно по `ratesDate`;
- `rate`, `baseRate` — цена **одной единицы** валюты в рублях по текущему и предыдущему наборам курсов.
  ЦБ публикует часть валют за 10, 100 и более единиц (например, JPY — за 100), сервис приводит их к одной единице;
- `crossRate` — стоимость одной единицы `code` в единицах `baseCode`;
- расчёт ведётся с точной десятичной арифметикой (brick/math), значения округляются до 4 знаков только при выдаче.
  `diff` считается по неокруглённым значениям, поэтому может отличаться от `value − valuePrev` на 0.0001.

**Ошибка:**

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

| HTTP | `error.code`           | Когда                                    |
|------|------------------------|------------------------------------------|
| 400  | `validation_error`     | Неверная дата, дата вне диапазона (с 1992-07-01 до завтра) или неверный код валюты (`details`) |
| 404  | `rate_not_found`       | У ЦБ нет курса валюты или набора курсов на дату (в сообщении указано, чего именно) |
| 404  | `not_found`            | Неизвестный маршрут                      |
| 405  | `method_not_allowed`   | Неподдерживаемый HTTP-метод (заголовок `Allow`) |
| 4xx  | `http_error`           | Прочие ошибки клиента                    |
| 502  | `upstream_unavailable` | cbr.ru недоступен                        |
| 502  | `parse_error`          | Не удалось разобрать ответ cbr.ru        |
| 500  | `internal_error`       | Прочие ошибки                            |

Для ошибок `5xx` клиент получает только общее сообщение; подробности пишутся в лог.

### Документация API (OpenAPI)

- Swagger UI: `http://localhost:8090/api/doc`
- спецификация OpenAPI в JSON: `http://localhost:8090/api/doc.json`

Описание собирается NelmioApiDocBundle из атрибутов `OpenApi\Attributes` в `CbrController`; общие схемы
(`RatesResponse`, `RateValues`, `Error`) лежат в `config/packages/nelmio_api_doc.yaml`.
Соответствие спецификации реальному API (пути, параметры, ответы, коды ошибок) проверяет `ApiDocFunctionalTest`.

---

## Warmup исторических данных

Warmup диспатчит сообщения в RabbitMQ (по одному на каждый календарный день, включая выходные), не ожидая обработки.
Период заканчивается датой `start-date` (по умолчанию — сегодня по Москве) и идёт на `--days` дней назад.
Worker забирает сообщения из очереди и прогревает Redis-кеш асинхронно.

```bash
# Прогрев за 180 дней (согласно ТЗ)
make warmup
# или
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates --days=180

# Прогрев за произвольное количество дней
make warmup-days DAYS=30

# Прогрев за 10 дней по заданную дату (2023-12-23 … 2024-01-01)
docker compose exec -u www-data app php bin/console app:cbr:warmup-rates 2024-01-01 --days=10
```

Прогресс обработки можно наблюдать в логах worker:

```bash
make logs-worker
```

---

## Тесты

```bash
make test
# или
docker compose exec -u www-data app vendor/bin/phpunit
```

Тесты не обращаются к внешним сервисам: в окружении `test` Messenger использует `in-memory://`, кеш — файловую систему.

---

## Качество кода

```bash
# Все проверки разом (статанализ + стиль + тесты)
make full-check

# По отдельности
make stan       # PHPStan, level 8
make cs-check   # проверка code style (php-cs-fixer, dry-run)
make cs-fix     # автоисправление стиля
make test       # PHPUnit
make audit      # composer audit: известные уязвимости в зависимостях
```

CI (GitHub Actions) запускает code style, PHPStan, PHPUnit, `composer audit` и smoke-тест Docker-стека
(`docker compose up --wait` + запросы через nginx, проверка worker и его подключения к RabbitMQ, прав на `var/`).

---

## Мониторинг и операционные команды

```bash
make ps               # статус контейнеров
make logs-app         # логи app
make logs-worker      # логи worker
make shell            # bash в контейнере app
make messenger-stats  # статистика очередей Messenger
make failed-show      # failed-сообщения
make failed-retry     # повторная обработка failed-сообщений
make composer-install # переустановка зависимостей (docker compose run --rm composer)
make rm-cache         # очистка var/cache из контейнера (если нет прав удалить с хоста)
make restart          # перезапуск стека
make down             # остановка
```

### RabbitMQ Management UI

`http://localhost:15673` (порт — `RABBITMQ_UI_PORT`; логин/пароль из `.env`: `RABBITMQ_DEFAULT_USER` / `RABBITMQ_DEFAULT_PASS`)

---

## Переменные окружения

Значения по умолчанию заданы в `.env` (Docker Compose использует его и для подстановки переменных в `docker-compose.yaml`).

| Переменная                | Описание                                     |
|---------------------------|----------------------------------------------|
| `APP_HTTP_PORT`           | Порт API на хосте (по умолчанию `8090`)      |
| `RABBITMQ_UI_PORT`        | Порт RabbitMQ UI на хосте (по умолчанию `15673`) |
| `REDIS_DSN`               | DSN для Redis                                |
| `MESSENGER_TRANSPORT_DSN` | DSN для RabbitMQ (AMQP)                      |
| `RABBITMQ_DEFAULT_USER`   | Логин RabbitMQ                               |
| `RABBITMQ_DEFAULT_PASS`   | Пароль RabbitMQ                              |
| `RABBITMQ_ERLANG_COOKIE`  | Erlang cookie RabbitMQ                       |

---

## Структура проекта

```
├── Makefile                      # Операционные команды
├── docker-compose.yaml           # Оркестрация контейнеров
├── .github/workflows/ci.yml      # CI: code style, PHPStan, PHPUnit, composer audit, smoke-тест
├── docker/
│   ├── nginx/conf.d/             # Nginx конфигурация
│   └── php-fpm/
│       ├── Dockerfile            # Образ PHP-FPM
│       ├── docker-entrypoint.sh  # App: проверка vendor, права на var/, cache:clear, php-fpm
│       └── worker-entrypoint.sh  # Worker: проверка vendor, setup-transports, consume
├── config/
│   ├── packages/
│   │   ├── messenger.yaml        # Транспорты RabbitMQ / in-memory (test)
│   │   ├── cache.yaml            # Redis кеш
│   │   └── framework.yaml        # HTTP клиент CBR с retry
│   └── services.yaml             # DI: привязки интерфейсов
├── src/
│   ├── Command/                  # app:cbr:warmup-rates
│   ├── Controller/               # GET /api/v1/cbr/rates/...
│   ├── Service/CbrRates/         # Калькулятор, HTTP-клиент cbr.ru, XML-парсер, поиск курса
│   ├── Infrastructure/Cache/     # CachedRatesProvider (Redis)
│   ├── Domain/
│   │   ├── Calendar/             # RatesCalendar: «сегодня» по Москве, допустимые даты, окончательность курсов
│   │   └── Currency/             # Value objects курсов (brick/math)
│   ├── Messenger/                # WarmupRatesMessage + handler
│   ├── Validator/                # Валидация запроса
│   ├── Dto/                      # DTO запроса, ответа и данных cbr.ru
│   └── Exception/                # Иерархия исключений + ExceptionHandler
└── tests/
    ├── Unit/                     # Unit-тесты
    ├── Integration/              # Парсинг XML на фикстуре
    └── Functional/               # WebTestCase: API и спецификация OpenAPI
```

---

## Архитектура

```
GET /api/v1/cbr/rates/{date}/{code}/{baseCode?}
        │
        ▼
  CbrController
        │
        ▼
  CbrRatesValidator  ──── ValidationException (400): формат, код валюты, диапазон дат (RatesCalendar)
        │
        ▼
  CbrRatesCalculator: набор на дату + предыдущий набор (tradingDate − 1 день)
        │  ├── нет набора на дату ─────────────── RateNotFoundException (404)
        │  └── RateFinder ─────────────────────── RateNotFoundException (404)
        │
        ▼
  CachedRatesProvider (Redis; прошлые даты — 30 дней, сегодня и завтра — 15 минут)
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

## Технологический стек

| Технология        | Версия                   | Роль                  |
|-------------------|--------------------------|-----------------------|
| PHP               | 8.5                      | Основной язык         |
| Symfony           | 8.2                      | Веб-фреймворк         |
| Symfony Messenger | 8.2                      | Async pipeline        |
| brick/math        | 0.18                     | Точная десятичная арифметика |
| RabbitMQ          | 4.4 (образ `4.4-management`)   | Брокер сообщений |
| Redis             | 8.12                     | Кеш курсов ЦБ         |
| Nginx             | 1.30                     | Веб-сервер            |
| NelmioApiDocBundle | 5 (swagger-php 7)       | OpenAPI, Swagger UI   |
| PHPUnit           | 10.5                     | Тестирование          |
| PHPStan           | 2 (level 8)              | Статический анализ    |
| PHP CS Fixer      | 3                        | Code style            |

---

## Лицензия

[MIT](LICENSE)
