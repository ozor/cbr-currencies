.PHONY: build up build-up down restart composer-install \
        warmup warmup-days \
        test stan cs-check cs-fix full-check audit \
        logs-app logs-worker shell ps messenger-stats failed-show failed-retry rm-cache

# Консольные команды, которые пишут в var/, выполняются от www-data (см. AGENTS.md).
APP_EXEC = docker compose exec -u www-data app
# Инструменты, которые читают или переписывают исходники (владелец — пользователь хоста), выполняются от root.
APP_EXEC_ROOT = docker compose exec app

# Количество дней для warmup-days по умолчанию: make warmup-days DAYS=30
DAYS ?= 180

export HOST_UID := $(shell id -u)

# ──────────────────────────────────────────────
#  Build & Lifecycle
# ──────────────────────────────────────────────

## Сборка образов
build:
	docker compose build

## Запуск всего стека (без warmup)
up:
	docker compose up -d

## Сборка и запуск за один шаг
build-up:
	docker compose up --build -d

## Остановка и удаление контейнеров
down:
	docker compose down

## Перезапуск всего стека
restart:
	docker compose restart

## Установка зависимостей Composer (одноразовый сервис composer)
composer-install:
	docker compose run --rm composer

# ──────────────────────────────────────────────
#  Warmup исторических данных (явная операция)
# ──────────────────────────────────────────────

## Прогрев кеша курсов за последние 180 дней.
## Запускать вручную после старта стека.
## Команда диспатчит сообщения в RabbitMQ; worker обрабатывает их асинхронно.
warmup:
	$(APP_EXEC) php bin/console app:cbr:warmup-rates --days=180

## Прогрев за произвольное количество дней: make warmup-days DAYS=30
warmup-days:
	$(APP_EXEC) php bin/console app:cbr:warmup-rates --days=$(DAYS)

# ──────────────────────────────────────────────
#  Тесты и качество кода
# ──────────────────────────────────────────────

## Запуск PHPUnit тестов (пишет в var/cache/test — от www-data).
## Сначала чистим тестовый контейнер: с APP_DEBUG=false устаревший кеш не пересобирается.
test:
	$(APP_EXEC) php bin/console cache:clear --env=test --no-warmup
	$(APP_EXEC) vendor/bin/phpunit

## PHPStan (level 8)
stan:
	$(APP_EXEC_ROOT) composer stan

## PHP CS Fixer: проверка стиля (dry-run)
cs-check:
	$(APP_EXEC_ROOT) composer cs-check

## PHP CS Fixer: исправление стиля (переписывает исходники — только от root)
cs-fix:
	$(APP_EXEC_ROOT) composer cs-fix

## Все проверки: статанализ + стиль + тесты
full-check:
	$(MAKE) stan cs-check test

## Проверка composer.lock на известные уязвимости (исключения с причинами — в composer.json, config.audit.ignore)
audit:
	docker compose run --rm composer audit --locked

# ──────────────────────────────────────────────
#  Операционные команды
# ──────────────────────────────────────────────

## Логи app-контейнера
logs-app:
	docker compose logs -f app

## Логи worker-контейнера
logs-worker:
	docker compose logs -f worker

## Bash-сессия в app-контейнере (root, для отладки)
shell:
	$(APP_EXEC_ROOT) bash

## Статус контейнеров
ps:
	docker compose ps

## Статус очередей Messenger
messenger-stats:
	$(APP_EXEC) php bin/console messenger:stats

## Failed сообщения
failed-show:
	$(APP_EXEC) php bin/console messenger:failed:show

## Повторная обработка failed сообщений
failed-retry:
	$(APP_EXEC) php bin/console messenger:failed:retry

## Очистка кеша Symfony (dev и test) от www-data
rm-cache:
	$(APP_EXEC) sh -c 'rm -rf var/cache/*'
