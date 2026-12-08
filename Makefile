.DEFAULT_GOAL := help

MON = docker compose -f compose.yaml -f compose.monitoring.yaml
.PHONY: help init build up down ps logs setup migrate migrate-status test sh psql mon-up mon-check mon-reload pg-monitoring seed-demo

help:
	@echo "make up | down | ps | logs | test | mon-up | mon-check"

init:
	@test -f .env || cp .env.example .env

build:
	docker compose build

up:
	docker compose up --build -d

setup: up

down:
	docker compose down

ps:
	docker compose ps

logs:
	docker compose logs -f

migrate:
	docker compose exec app php bin/migrate up

migrate-status:
	docker compose exec app php bin/migrate status

test:
	docker compose exec -T app php tests/kanban.php

sh:
	docker compose exec app sh

psql:
	docker compose exec db sh -c 'psql -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'

mon-up:
	$(MON) up --build -d

seed-demo:
	docker compose exec app php bin/seed-demo

pg-monitoring:
	$(MON) exec db sh /docker-entrypoint-initdb.d/02-monitoring.sh

mon-check:
	$(MON) exec prometheus promtool check config /etc/prometheus/prometheus.yml
	$(MON) exec prometheus promtool test rules /etc/prometheus/tests/note-writes.yml
	$(MON) exec alertmanager amtool check-config /etc/alertmanager/alertmanager.yml

mon-reload:
	$(MON) restart prometheus alertmanager grafana
