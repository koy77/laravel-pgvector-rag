SHELL := /bin/bash

.PHONY: help up down install key demo test analyse lint seed fresh logs serve

help:
	@echo "up       - start PostgreSQL 16 + pgvector on :5439"
	@echo "down     - stop the database (data stays in the kb_pgdata volume)"
	@echo "install  - composer install, .env, app key, migrate"
	@echo "serve    - run the demo on http://127.0.0.1:8000"
	@echo "demo     - seed the corpus, index it and print the retrieval trace"
	@echo "test     - PHPUnit against the kb_test database"
	@echo "analyse  - PHPStan (larastan, level 8)"
	@echo "lint     - Pint in test mode"
	@echo "fresh    - drop the schema, re-seed and re-index"

serve:
	php artisan serve --host=127.0.0.1 --port=8000

up:
	docker compose up -d db
	@docker compose exec db sh -c 'pg_isready -U kb -d kb' >/dev/null 2>&1 || sleep 3

down:
	docker compose down

install: 
	composer install
	@test -f .env || cp .env.example .env
	@php artisan key:generate --ansi
	@php artisan migrate --force --ansi

seed:
	php artisan db:seed --class=KbDemoSeeder --force
	php artisan kb:index --sync

demo:
	php artisan kb:demo

fresh:
	php artisan migrate:fresh --force
	php artisan kb:demo --fresh

test:
	php artisan test

analyse:
	php vendor/bin/phpstan analyse --memory-limit=1G

lint:
	php vendor/bin/pint --test

logs:
	docker compose logs -f db
