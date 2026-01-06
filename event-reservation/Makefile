.PHONY: up down build test lint lint-check stan migrate seed shell fresh load-test load-test-seed help demo

# Default target
help:
	@echo "Event Reservation System - Available Commands"
	@echo "=============================================="
	@echo "  make up              - Start Docker containers"
	@echo "  make down            - Stop Docker containers"
	@echo "  make build           - Build Docker images"
	@echo "  make test            - Run PHPUnit tests (excluding HTTP concurrency)"
	@echo "  make test-all        - Run all tests including HTTP concurrency"
	@echo "  make test-concurrency      - Run HTTP concurrency tests (N=50, CI default)"
	@echo "  make test-concurrency-full - Run HTTP concurrency tests (N=200, authoritative)"
	@echo "  make lint            - Run Laravel Pint (fix code style)"
	@echo "  make lint-check      - Run Laravel Pint (check only)"
	@echo "  make stan            - Run PHPStan (static analysis)"
	@echo "  make migrate         - Run database migrations"
	@echo "  make seed            - Run database seeders"
	@echo "  make fresh           - Fresh migrate and seed"
	@echo "  make shell           - Open shell in app container"
	@echo "  make load-test       - Run canonical load test"
	@echo "  make load-test-seed  - Seed load test users then run test"
	@echo "  make verify          - Run consistency verification"
	@echo "  make demo            - Full verification (migrate, test, verify, concurrency N=50)"

# Docker commands
up:
	docker-compose up -d

down:
	docker-compose down

build:
	docker-compose build --no-cache

# Development commands
test:
	docker-compose exec app php artisan test --exclude-group=concurrency-http

test-all:
	docker-compose exec app php artisan test --exclude-group=concurrency-http
	docker-compose exec app ./vendor/bin/phpunit --configuration=phpunit-concurrency.xml

test-concurrency:
	docker-compose exec app ./vendor/bin/phpunit --configuration=phpunit-concurrency.xml

test-concurrency-full:
	docker-compose exec -e CONCURRENCY_TEST_USERS=200 app ./vendor/bin/phpunit --configuration=phpunit-concurrency.xml

lint:
	docker-compose exec app ./vendor/bin/pint

lint-check:
	docker-compose exec app ./vendor/bin/pint --test

stan:
	docker-compose exec app ./vendor/bin/phpstan analyse

migrate:
	docker-compose exec app php artisan migrate

seed:
	docker-compose exec app php artisan db:seed

fresh:
	docker-compose exec app php artisan migrate:fresh --seed

shell:
	docker-compose exec app bash

# Load testing
load-test-seed:
	docker-compose exec app php artisan db:seed --class=LoadTestSeeder
	./tests/load/load_test.sh

load-test:
	./tests/load/load_test.sh

# Consistency verification
verify:
	docker-compose exec app php artisan reservations:verify-consistency

# Install dependencies (first time setup)
install:
	docker-compose exec app composer install
	docker-compose exec app php artisan key:generate
	docker-compose exec app php artisan migrate --seed

# Full verification demo (one-command proof)
demo:
	@echo "=========================================="
	@echo "Event Reservation System - Full Demo"
	@echo "=========================================="
	@echo ""
	@echo "[1/5] Running migrations..."
	docker-compose exec app php artisan migrate:fresh --seed
	@echo ""
	@echo "[2/5] Running lint check..."
	docker-compose exec app ./vendor/bin/pint --test
	@echo ""
	@echo "[3/5] Running static analysis..."
	docker-compose exec app ./vendor/bin/phpstan analyse
	@echo ""
	@echo "[4/5] Running unit/feature tests..."
	docker-compose exec app php artisan test --exclude-group=concurrency-http
	@echo ""
	@echo "[5/5] Running consistency verification..."
	docker-compose exec app php artisan reservations:verify-consistency
	@echo ""
	@echo "=========================================="
	@echo "✅ All checks passed!"
	@echo "=========================================="
	@echo ""
	@echo "Optional: Run 'make test-concurrency' for N=50 HTTP concurrency test"
	@echo "Optional: Run 'make test-concurrency-full' for N=200 authoritative proof"
