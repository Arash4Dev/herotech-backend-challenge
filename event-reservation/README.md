# Event Reservation System

> **Spec/Docs Version: v1.0 (locked)**

[![CI](https://github.com/Arash4Dev/herotech-backend-challenge/actions/workflows/ci.yml/badge.svg)](https://github.com/Arash4Dev/herotech-backend-challenge/actions/workflows/ci.yml)

A Laravel-based event reservation system with **Zero Oversell Guarantee** - the number of confirmed reservations will never exceed event capacity, even under heavy concurrent load.

---

## 🎯 For Judges: Quick Verification

```bash
# 1. Full verification (lint + stan + tests + consistency)
make demo

# 2. Zero Oversell proof with N=200 concurrent users (authoritative)
CONCURRENCY_TEST_USERS=200 make test-concurrency-full

# 3. Load test script (optional)
./tests/load/load_test.sh
```

See [SUBMISSION.md](SUBMISSION.md) for expected outputs and detailed verification steps.

📖 **[راهنمای فارسی نصب و اجرا](docs/INSTALL_FA.md)**

---

## Features

- ✅ **Zero Oversell**: Atomic capacity control via MySQL transactions
- ✅ **Idempotency**: Duplicate-safe reservations with Idempotency-Key header
- ✅ **Rate Limiting**: Redis-backed per-user rate limits
- ✅ **Consistency Verification**: Built-in command to verify data integrity

## Quick Start (Docker)

```bash
# 1. Start services
make up

# 2. Install dependencies and setup
make install

# 3. Run tests
make test

# 4. Full verification (one command)
make demo
```

## Quick Start (Without Docker)

```bash
# Install dependencies
composer install

# Copy environment file
cp .env.example .env

# Generate app key
php artisan key:generate

# Configure database in .env (MySQL 8.0 required)
# DB_CONNECTION=mysql
# DB_HOST=127.0.0.1
# DB_DATABASE=event_reservation
# DB_USERNAME=root
# DB_PASSWORD=

# Run migrations
php artisan migrate --seed

# Start server
php artisan serve
```

## API Endpoints (Quick Reference)

| Method | Path | Auth | Idempotency | Rate Limit |
|--------|------|------|-------------|------------|
| GET | /api/v1/health | ❌ | ❌ | 60/min |
| GET | /api/v1/events | ❌ | ❌ | 60/min |
| GET | /api/v1/events/{id} | ❌ | ❌ | 60/min |
| POST | /api/v1/events | ✅ | ❌ | 60/min |
| POST | /api/v1/events/{id}/reservations | ✅ | ✅ | 10/min |
| GET | /api/v1/me/reservations | ✅ | ❌ | 60/min |
| POST | /api/v1/reservations/{id}/cancel | ✅ | ❌ | 10/min |

See [docs/openapi.yaml](docs/openapi.yaml) for full API specification with examples.

## Running Tests

### Unit & Feature Tests (SQLite, fast)

```bash
make test
# یا دستی:
docker compose exec app php artisan test --exclude-group=concurrency-http
```

**Result**: ~150 tests, ~40 seconds

### HTTP Concurrency Tests (MySQL, real parallel)

```bash
# N=50 users (CI default, ~30 seconds)
make test-concurrency

# N=200 users (authoritative Zero Oversell proof, ~60 seconds)
make test-concurrency-full
```

**Expected Results (N=200, capacity=10)**:
| Metric | Expected |
|--------|----------|
| 201 Created | 10 |
| 409 EVENT_FULL | 190 |
| 409 RESERVATION_EXISTS | 0 |
| reserved_count | 10 |

### All Tests Combined

```bash
make test-all
```

### Consistency Verification

```bash
make verify
# or
docker compose exec app php artisan reservations:verify-consistency
```

## `make demo` - One Command Verification

The `make demo` command runs a complete verification sequence:

```
[1/5] Running migrations (fresh)
[2/5] Running lint check (Pint)
[3/5] Running static analysis (PHPStan)
[4/5] Running unit/feature tests
[5/5] Running consistency verification
```

**Note**: Requires Docker. If Docker is not available, run each step manually:
```bash
php artisan migrate:fresh --seed
./vendor/bin/pint --test
./vendor/bin/phpstan analyse
php artisan test --exclude-group=concurrency-http
php artisan reservations:verify-consistency
```

## Curl Examples

### Health Check

```bash
curl -X GET http://localhost/api/v1/health \
  -H "Accept: application/json"
```

Response:
```json
{
  "success": true,
  "data": {
    "status": "healthy",
    "services": {"mysql": "up", "redis": "up"}
  },
  "request_id": "550e8400-e29b-41d4-a716-446655440000"
}
```

### List Events

```bash
curl -X GET "http://localhost/api/v1/events?page=1&per_page=10" \
  -H "Accept: application/json"
```

### Create Event (requires auth)

```bash
curl -X POST http://localhost/api/v1/events \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -d '{
    "title": "Tech Conference 2026",
    "description": "Annual technology conference",
    "starts_at": "2026-06-01T09:00:00Z",
    "ends_at": "2026-06-01T18:00:00Z",
    "capacity": 100
  }'
```

### Create Reservation (with idempotency)

```bash
curl -X POST http://localhost/api/v1/events/1/reservations \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Idempotency-Key: unique-key-123"
```

### List User's Reservations

```bash
curl -X GET "http://localhost/api/v1/me/reservations?status=confirmed" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

### Cancel Reservation

```bash
curl -X POST http://localhost/api/v1/reservations/1/cancel \
  -H "Accept: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

## Architecture

- **PHP 8.2** + **Laravel 11**
- **MySQL 8.0** with atomic capacity control (InnoDB transactions)
- **Redis 7** for rate limiting and idempotency cache
- All datetimes stored in **UTC** (ISO8601 format)

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for detailed technical decisions and correctness properties.

## Known Tradeoffs

| Decision | Tradeoff | Rationale |
|----------|----------|-----------|
| SQLite for unit tests | Some MySQL constraints enforced via service layer | Fast test execution |
| MySQL for concurrency tests | Slower but accurate | Tests real locking behavior |
| Per-user rate limiting only | No per-IP protection | Simplicity |

## Out of Scope

| Feature | Notes |
|---------|-------|
| Role-based access control (RBAC) | Any authenticated user can create events |
| Event status lifecycle | Only PUBLISHED status used |
| Per-IP rate limiting | Only per-user implemented |
| Payment integration | Not in requirements |

## How to Judge Quickly

برای داوری سریع، این دستورات رو به ترتیب اجرا کنید:

```bash
# 1. Full verification (lint + stan + tests + consistency)
make demo

# 2. Zero Oversell proof with N=50 concurrent users
make test-concurrency

# 3. Authoritative Zero Oversell proof with N=200 concurrent users
make test-concurrency-full

# 4. Load test (optional, requires curl + jq)
./tests/load/load_test.sh
```

| Command | Duration | What it proves |
|---------|----------|----------------|
| `make demo` | ~60s | Code quality + all tests pass + consistency |
| `make test-concurrency` | ~30s | Zero Oversell with N=50 |
| `make test-concurrency-full` | ~60s | Zero Oversell with N=200 (authoritative) |
| `load_test.sh` | ~10s | Real HTTP load behavior |

## Makefile Commands

```bash
make help                    # Show all commands
make up                      # Start Docker containers
make down                    # Stop Docker containers
make install                 # First-time setup (composer, migrate, seed)
make test                    # Run unit/feature tests (SQLite)
make test-concurrency        # Run HTTP concurrency tests (N=50)
make test-concurrency-full   # Run HTTP concurrency tests (N=200)
make test-all                # Run all tests
make lint                    # Fix code style (Pint)
make stan                    # Static analysis (PHPStan)
make verify                  # Run consistency verification
make demo                    # Full verification sequence
make fresh                   # Fresh migrate and seed
make shell                   # Open shell in app container
```

## Canonical Specs & Docs

| Type | Path |
|------|------|
| Requirements | `.kiro/specs/event-reservation-system/requirements.md` |
| Design | `.kiro/specs/event-reservation-system/design.md` |
| Tasks | `.kiro/specs/event-reservation-system/tasks.md` |
| OpenAPI | `docs/openapi.yaml` |
| Architecture | `docs/ARCHITECTURE.md` |

## License

MIT
