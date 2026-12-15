.DEFAULT_GOAL := help

.PHONY: help init build up down ps logs setup migrate migrate-status test sh psql

help:
	@echo "make up | down | ps | logs | test"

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
