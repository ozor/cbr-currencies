.PHONY: build up build-up down restart composer-install \
        warmup warmup-days \
        test stan cs-check cs-fix full-check audit \
        logs-app logs-worker shell ps messenger-stats failed-show failed-retry rm-cache

# Console commands that write to var/ run as www-data (see AGENTS.md).
# Консольные команды, которые пишут в var/, выполняются от www-data (см. AGENTS.md).
APP_EXEC = docker compose exec -u www-data app
# Tools that read or rewrite the sources (owned by the host user) run as root.
# Инструменты, которые читают или переписывают исходники (владелец — пользователь хоста), выполняются от root.
APP_EXEC_ROOT = docker compose exec app

# Default number of days for warmup-days: make warmup-days DAYS=30
# Количество дней для warmup-days по умолчанию: make warmup-days DAYS=30
DAYS ?= 180

export HOST_UID := $(shell id -u)

# ──────────────────────────────────────────────
#  Build & Lifecycle
#  Сборка и жизненный цикл
# ──────────────────────────────────────────────

## Build the images
## Сборка образов
build:
	docker compose build

## Start the whole stack (no warmup)
## Запуск всего стека (без warmup)
up:
	docker compose up -d

## Build and start in one step
## Сборка и запуск за один шаг
build-up:
	docker compose up --build -d

## Stop and remove the containers
## Остановка и удаление контейнеров
down:
	docker compose down

## Restart the whole stack
## Перезапуск всего стека
restart:
	docker compose restart

## Install Composer dependencies (one-shot composer service)
## Установка зависимостей Composer (одноразовый сервис composer)
composer-install:
	docker compose run --rm composer

# ──────────────────────────────────────────────
#  Historical rates warmup (explicit operation)
#  Warmup исторических данных (явная операция)
# ──────────────────────────────────────────────

## Warm up the rates cache for the last 180 days.
## Run it manually after the stack is up.
## The command dispatches messages to RabbitMQ; the worker processes them asynchronously.
## Прогрев кеша курсов за последние 180 дней.
## Запускать вручную после старта стека.
## Команда диспатчит сообщения в RabbitMQ; worker обрабатывает их асинхронно.
warmup:
	$(APP_EXEC) php bin/console app:cbr:warmup-rates --days=180

## Warmup for any number of days: make warmup-days DAYS=30
## Прогрев за произвольное количество дней: make warmup-days DAYS=30
warmup-days:
	$(APP_EXEC) php bin/console app:cbr:warmup-rates --days=$(DAYS)

# ──────────────────────────────────────────────
#  Tests and code quality
#  Тесты и качество кода
# ──────────────────────────────────────────────

## Run PHPUnit (writes to var/cache/test, so as www-data).
## Clears the test container first: with APP_DEBUG=false a stale cache is never rebuilt.
## Запуск PHPUnit тестов (пишет в var/cache/test — от www-data).
## Сначала чистим тестовый контейнер: с APP_DEBUG=false устаревший кеш не пересобирается.
test:
	$(APP_EXEC) php bin/console cache:clear --env=test --no-warmup
	$(APP_EXEC) vendor/bin/phpunit

## PHPStan (level 8)
stan:
	$(APP_EXEC_ROOT) composer stan

## PHP CS Fixer: check code style (dry-run)
## PHP CS Fixer: проверка стиля (dry-run)
cs-check:
	$(APP_EXEC_ROOT) composer cs-check

## PHP CS Fixer: fix code style (rewrites the sources, so as root only)
## PHP CS Fixer: исправление стиля (переписывает исходники — только от root)
cs-fix:
	$(APP_EXEC_ROOT) composer cs-fix

## All checks: static analysis + code style + tests
## Все проверки: статанализ + стиль + тесты
full-check:
	$(MAKE) stan cs-check test

## Check composer.lock for known vulnerabilities (ignored ones, with reasons, are in composer.json, config.audit.ignore)
## Проверка composer.lock на известные уязвимости (исключения с причинами — в composer.json, config.audit.ignore)
audit:
	docker compose run --rm composer audit --locked

# ──────────────────────────────────────────────
#  Operations
#  Операционные команды
# ──────────────────────────────────────────────

## app container logs
## Логи app-контейнера
logs-app:
	docker compose logs -f app

## worker container logs
## Логи worker-контейнера
logs-worker:
	docker compose logs -f worker

## Bash session in the app container (root, for debugging)
## Bash-сессия в app-контейнере (root, для отладки)
shell:
	$(APP_EXEC_ROOT) bash

## Container status
## Статус контейнеров
ps:
	docker compose ps

## Messenger queue status
## Статус очередей Messenger
messenger-stats:
	$(APP_EXEC) php bin/console messenger:stats

## Failed messages
## Failed сообщения
failed-show:
	$(APP_EXEC) php bin/console messenger:failed:show

## Retry failed messages
## Повторная обработка failed сообщений
failed-retry:
	$(APP_EXEC) php bin/console messenger:failed:retry

## Clear the Symfony cache (dev and test) as www-data
## Очистка кеша Symfony (dev и test) от www-data
rm-cache:
	$(APP_EXEC) sh -c 'rm -rf var/cache/*'
