# Implementation Plan: Event Reservation System

## Overview

این پلن پیاده‌سازی سیستم مدیریت رویداد و رزرو را به تسک‌های قابل اجرا تقسیم می‌کند. هر تسک شامل Definition of Done است و ترتیب اجرا به گونه‌ای است که هر مرحله قابل تست و دمو باشد.

**Primary Goal**: Zero Oversell - تعداد رزروهای تاییدشده هرگز از ظرفیت بیشتر نشود.

## Tasks

- [x] 1. Project Scaffold & Tooling
  - [x] 1.1 Create Laravel 11 project with PHP 8.2
    - Run `composer create-project laravel/laravel event-reservation`
    - Configure `.env.example` with all required variables (DB, Redis, Auth toggle)
    - _Requirements: 12.7_
  
  - [x] 1.2 Setup Docker environment
    - Create `Dockerfile` for PHP 8.2-fpm
    - Create `docker-compose.yml` with app, nginx, mysql:8.0.36, redis:7 services (pinned versions)
    - Add healthchecks for mysql and redis with proper depends_on
    - Create `docker/nginx/default.conf`
    - _Requirements: 12.1, 12.2_
  
  - [x] 1.3 Setup development tooling
    - Install Laravel Pint: `composer require laravel/pint --dev`
    - Install PHPStan: `composer require phpstan/phpstan --dev`
    - Create `phpstan.neon` with level 5
    - Create `Makefile` with targets: up, down, build, test, lint, stan, migrate, seed, shell
    - _Requirements: 13.1, 13.2, 12.3_
  
  - [x] 1.4 Setup GitHub Actions CI
    - Create `.github/workflows/ci.yml`
    - Configure jobs: lint (pint), static analysis (phpstan), tests (phpunit)
    - **REQUIRED**: Add job for ConcurrencyTest with docker-compose:
      - Start services: `docker-compose up -d`
      - Wait for healthy: `docker-compose exec app php artisan migrate --seed`
      - Run concurrency tests: `docker-compose exec app php artisan test --group=concurrency`
    - Add CI badge to README
    - _Requirements: 13.3, 13.4_

- [x] 2. Checkpoint - Verify scaffold
  - Docker containers start successfully
  - `make lint` and `make stan` pass on empty project
  - CI workflow runs (even if tests are placeholder)

- [x] 3. Database & Migrations
  - [x] 3.1 Create events migration
    - Columns: id, title, description, starts_at, ends_at, capacity, reserved_count, status, timestamps
    - Add CHECK constraints for capacity >= 1, starts_at < ends_at, reserved_count <= capacity
    - Add index on (status, starts_at)
    - _Requirements: 9.1, 9.4_
  
  - [x] 3.2 Create reservations migration
    - Columns: id, event_id, user_id, status, canceled_at, timestamps
    - Add UNIQUE index on (event_id, user_id)
    - Add indexes on (user_id, status) and (event_id, status)
    - Add foreign keys with ON DELETE CASCADE
    - _Requirements: 9.2, 9.3, 9.5, 9.6, 9.7_
  
  - [x] 3.3 Create seeders
    - UserSeeder: Create test users with tokens
    - EventSeeder: Create sample events with various capacities
    - **LoadTestSeeder**: Create 200 users with tokens, output to `storage/load_test_tokens.txt`
      - Each line: one Bearer token
      - Used by `tests/load/load_test.sh` for true multi-user concurrency
    - _Requirements: 11.9_

- [x] 4. Core Domain Layer
  - [x] 4.1 Create Enums
    - `app/Enums/EventStatus.php` with PUBLISHED
    - `app/Enums/ReservationStatus.php` with CONFIRMED, CANCELED
    - _Requirements: 1.2 (status field)_
  
  - [x] 4.2 Create Event model
    - Define fillable, casts (dates, enums)
    - Add `reservations()` relationship
    - Add `getRemainingCapacityAttribute()` accessor
    - _Requirements: 1.6_
  
  - [x] 4.3 Create Reservation model
    - Define fillable, casts
    - Add `event()` and `user()` relationships
    - _Requirements: 4.2_
  
  - [x] 4.4 Create model factories
    - EventFactory with realistic data
    - ReservationFactory
    - _Requirements: 11.1_

- [x] 5. Custom Exceptions
  - [x] 5.1 Create domain exceptions
    - `EventFullException` (409)
    - `ReservationExistsException` (409)
    - `AlreadyCanceledException` (409)
    - `ReservationNotFoundException` (404)
    - `EventNotFoundException` (404)
    - `ForbiddenException` (403)
    - _Requirements: 7.5_
  
  - [x] 5.2 Customize Exception Handler
    - Map exceptions to HTTP status codes and error codes
    - Implement JSON error response format
    - Hide stack traces in production
    - **CRITICAL**: Always set X-Request-ID header in error responses (with fallback UUID if middleware didn't run)
    - **CRITICAL**: Always include request_id in response body for errors
    - _Requirements: 7.4, 7.7, 7.8_

- [x] 6. Checkpoint - Verify domain layer
  - Migrations run successfully: `make migrate`
  - Seeders work: `make seed`
  - Models can be instantiated in tinker

- [x] 7. Middleware Layer
  - [x] 7.1 Create RequestIdMiddleware
    - Generate UUID for each request (ALWAYS server-generated, never accept from client)
    - Store in request attributes
    - Add to log context with `Log::withContext()`
    - Add X-Request-ID response header
    - If client sends X-Correlation-ID:
      - Validate: max 128 chars, no control characters
      - Truncate/sanitize if invalid
      - Store separately for distributed tracing (do NOT use as request_id)
    - _Requirements: 10.5, 10.6, 7.8_
  
  - [x] 7.2 Create ForceJsonResponseMiddleware
    - Set Accept: application/json for API routes
    - Return 406 if Accept doesn't include application/json
    - Return 415 if body exists and Content-Type is not application/json
    - _Requirements: 7.3, 7.4_
  
  - [x] 7.3 Create IdempotencyMiddleware
    - Check Redis for cached response
    - Cache terminal responses (201, 409, 422) without request_id
    - Regenerate request_id on replay
    - Add X-Idempotency-Replayed header
    - Validate Idempotency-Key header (length 1-256, alphanumeric + dash/underscore)
    - Return 400 for invalid key format
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6_
  
  - [x] 7.4 Configure Rate Limiting
    - Define `reserve` limiter: 10/min per user
    - Define `cancel` limiter: 10/min per user
    - Define `read` limiter: 60/min per user
    - Define `api` limiter: 60/min per user
    - Return 429 with Retry-After header and RATE_LIMITED code with retry_after_seconds in details
    - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.5_
  
  - [x] 7.5 Register middleware in bootstrap/app.php
    - **Execution Order (CRITICAL)**: RequestId → ForceJson → Idempotency → Throttle
    - **Rationale**: Idempotency before Throttle ensures cached replays don't consume rate limit quota
    - Add to api middleware group in correct order
    - Registered throttle middleware aliases for rate limiting
    - _Requirements: 7.1_

- [x] 8. Services Layer
  - [x] 8.1 Create IdempotencyService
    - `getKey(userId, eventId, key): string`
    - `getCachedResponse(key): ?array`
    - `cacheResponse(key, statusCode, body): void`
    - `shouldCache(statusCode): bool`
    - Use Redis with 24h TTL
    - _Requirements: 3.1-3.7_
  
  - [x] 8.2 Create EventService
    - `create(data): Event`
    - `findById(id): ?Event`
    - `list(filters, perPage): Paginator`
    - `incrementReservedCount(eventId): bool` (atomic UPDATE)
    - `decrementReservedCount(eventId): bool` (atomic UPDATE)
    - _Requirements: 1.1-1.7_
  
  - [x] 8.3 Create ReservationService (Critical)
    - `reserve(eventId, userId): Reservation`
      - BEGIN TRANSACTION
      - SELECT FOR UPDATE existing reservation
      - Check if CONFIRMED → throw ReservationExistsException
      - Atomic increment reserved_count
      - If affected=0 → throw EventFullException
      - Insert or reactivate reservation
      - **Unique Violation Handling**: If INSERT fails with duplicate key (race condition edge case), catch QueryException, map to ReservationExistsException, transaction rollback ensures reserved_count is not orphaned
      - COMMIT
    - `cancel(reservationId, userId): Reservation`
      - Fetch reservation, check ownership and status
      - BEGIN TRANSACTION
      - Update status to CANCELED
      - Decrement reserved_count
      - Log critical if decrement fails
      - COMMIT
    - `getUserReservations(userId, status, perPage): Paginator`
    - _Requirements: 2.1-2.4, 4.1-4.4, 5.1-5.4_

  - [x] 8.4 Write unit tests for ReservationService
    - Test successful reservation creation
    - Test EventFullException when capacity reached
    - Test ReservationExistsException for duplicate
    - Test reactivation of CANCELED reservation
    - Test successful cancellation
    - Test AlreadyCanceledException
    - Test ForbiddenException for wrong user
    - **Property 1: Capacity Invariant**
    - **Property 3: Single Active Reservation**
    - **Validates: Requirements 2.2, 2.3**

  - [x] 8.5 Add deadlock/lock timeout retry handling
    - Implement bounded retry (max 3 attempts) with jitter backoff
    - Handle MySQL deadlock (error 1213) and lock wait timeout (error 1205)
    - Log retry attempts for observability
    - _Requirements: 2.6 (race condition handling)_

- [x] 9. Checkpoint - Verify services
  - Unit tests pass: `make test`
  - Services can be called from tinker
  - Transaction rollback works correctly

- [x] 10. API Resources
  - [x] 10.1 Create EventResource and EventCollection
    - Include remaining_capacity calculation
    - _Requirements: 1.6_
  
  - [x] 10.2 Create ReservationResource and ReservationCollection
    - Include event relationship when loaded
    - _Requirements: 4.2_
  
  - [x] 10.3 Create ApiResponse trait/helper
    - `success(data, meta, statusCode)`
    - `error(code, message, details, statusCode)`
    - Include request_id in all responses
    - _Requirements: 7.3, 7.4_

- [x] 11. Form Requests
  - [x] 11.1 Create StoreEventRequest
    - Validate title (required, max:255)
    - Validate description (nullable)
    - Validate starts_at (required, date, after:now)
    - Validate ends_at (required, date, after:starts_at)
    - Validate capacity (required, integer, min:1)
    - _Requirements: 1.3, 1.4, 1.7_
  
  - [x] 11.2 Create StoreReservationRequest
    - Validate event exists
    - _Requirements: 2.1_

- [x] 12. Controllers
  - [x] 12.1 Create EventController
    - `store(StoreEventRequest): JsonResponse` - Create event
    - `index(Request): JsonResponse` - List events with pagination
    - `show(int $id): JsonResponse` - Event details
    - _Requirements: 1.1-1.7, 7.2_
  
  - [x] 12.2 Create ReservationController
    - `store(StoreReservationRequest, int $eventId): JsonResponse` - Create reservation
    - `index(Request): JsonResponse` - User's reservations (/me/reservations)
    - `cancel(int $id): JsonResponse` - Cancel reservation
    - _Requirements: 2.1, 4.1-4.4, 5.1-5.4, 7.2_
  
  - [x] 12.3 Create HealthController
    - Check MySQL with SELECT 1
    - Check Redis with PING
    - Return appropriate status and response format
    - _Requirements: 10.1-10.4_

- [x] 13. Routes
  - [x] 13.1 Define API routes in routes/api.php
    - POST /v1/events (auth required)
    - GET /v1/events (public)
    - GET /v1/events/{id} (public)
    - POST /v1/events/{id}/reservations (auth required, rate limited, idempotency)
    - GET /v1/me/reservations (auth required)
    - POST /v1/reservations/{id}/cancel (auth required, rate limited)
    - GET /v1/health (public)
    - _Requirements: 7.2, 8.2, 8.3_

- [x] 14. Authentication
  - [x] 14.1 Configure Laravel Sanctum
    - Install if not present
    - Configure token authentication
    - _Requirements: 8.1_
  
  - [x] 14.2 Implement AUTH_ENABLED toggle
    - Check APP_ENV for safety (only testing/local)
    - Create TestAuthMiddleware for when disabled
    - _Requirements: 8.7, 8.8_

- [x] 15. Checkpoint - Verify API endpoints
  - All endpoints respond correctly
  - Auth works (with and without toggle)
  - Rate limiting works
  - Error responses follow format

- [x] 16. Feature Tests
  - [x] 16.1 Write EventApiTest
    - Test create event success
    - Test create event validation errors
    - Test list events with pagination
    - Test get event details
    - _Requirements: 1.1-1.7, 11.2_
  
  - [x] 16.2 Write ReservationApiTest
    - Test create reservation success
    - Test EVENT_FULL error
    - Test RESERVATION_EXISTS error
    - Test reactivation of canceled reservation
    - Test list user reservations
    - Test cancel reservation success
    - Test ALREADY_CANCELED error
    - Test FORBIDDEN error
    - Test NOT_FOUND error
    - _Requirements: 2.1-2.4, 4.1-4.4, 5.1-5.4, 11.2_
  
  - [x] 16.3 Write HealthApiTest
    - Test healthy response
    - Test unhealthy response (mock failure)
    - _Requirements: 10.1-10.4, 11.2_
  
  - [x] 16.4 Write IdempotencyTest
    - Test same key returns cached response
    - Test different key processes normally
    - Test request_id is different on replay
    - Test X-Idempotency-Replayed header is present on replay
    - **Test replay does NOT consume rate limit quota** (verify middleware order)
    - **Property 4: Idempotent Reservation Creation**
    - **Validates: Requirements 3.2, 3.3**
  
  - [x] 16.5 Write RateLimitTest
    - Test 429 after exceeding limit
    - Test Retry-After header
    - **Property 7: Rate Limit Enforcement**
    - **Validates: Requirements 6.1, 6.4**

- [x] 16.6 Write ConcurrencyTest (TRUE parallel via Guzzle Pool) [REQUIRED - Zero Oversell Proof]
  - Use Guzzle Pool with `concurrency: N` for TRUE parallel HTTP requests
  - **Parameterized N**: Default N=50 (CI), N=200 (authoritative proof via CONCURRENCY_TEST_USERS env)
  - Test N parallel requests from different users, exactly 10 succeed (201), (N-10) get EVENT_FULL (409)
  - **CRITICAL**: Assert RESERVATION_EXISTS == 0 with explicit bug detection message
  - Test same user sending 2 parallel requests: 1 success (201) + 1 RESERVATION_EXISTS (409)
  - **Test idempotency under concurrency**: 2 parallel requests with same Idempotency-Key
    - Expected: 1 success + 1 replay OR 1 success + 1 RESERVATION_EXISTS
    - reserved_count MUST be exactly 1
  - Verify reserved_count matches exactly the number of CONFIRMED reservations
  - **Note**: Requires running app server (docker or `php artisan serve`)
  - **CI Integration**: Add @group concurrency-http, run with docker-compose up in CI
  - **Makefile targets**: `make test-concurrency` (N=50), `make test-concurrency-full` (N=200)
  - **Property 2: Consistency Invariant**
  - **Validates: Requirements 2.2, 2.3, 2.4, 3.2 (idempotency)**

- [x] 16.7 Write DoubleCancelTest [REQUIRED - Anti-Double-Decrement Proof]
  - Test cancel twice, second returns ALREADY_CANCELED
  - Test reserved_count decremented exactly once
  - **Property 5: Anti-Double-Decrement**
  - **Validates: Requirements 5.2, 5.3**

- [x] 16.8 Write ErrorFormatContractTest
  - Assert all error responses (401/403/404/409/422/429/500/503) have consistent format
  - Assert request_id is always present in error responses
  - _Requirements: 7.3, 7.4, 7.8_

- [x] 17. Checkpoint - All tests pass [MANDATORY FOR DELIVERY]
  - Run `make test` - all green
  - Run `make lint` - no issues
  - Run `make stan` - no errors
  - **REQUIRED**: ConcurrencyTest (16.6) MUST pass - this proves Zero Oversell
  - **REQUIRED**: DoubleCancelTest (16.7) MUST pass - this proves Anti-Double-Decrement
  - **Without these two tests passing, delivery is REJECTED**

- [x] 18. Consistency Verification
  - [x] 18.1 Create VerifyConsistencyCommand
    - Compare reserved_count with COUNT(CONFIRMED)
    - Report inconsistencies
    - Return exit code for CI
    - _Requirements: 2.4_
  
  - [x]* 18.2 Add consistency check to test suite
    - Run after concurrency tests
    - **Property 2: Consistency Invariant**
    - **Validates: Requirements 2.4**

- [x] 19. Load Testing
  - [x] 19.1 Create load test script
    - Create `tests/load/load_test.sh` (canonical name - use this everywhere)
    - **CRITICAL**: Use 200 DIFFERENT user tokens (from LoadTestSeeder output)
    - **CRITICAL**: Capture BOTH status code AND response body for each request
    - Use background jobs with worker script for true parallel execution
    - Parse `error.code` from 409 responses using jq to distinguish EVENT_FULL from RESERVATION_EXISTS
    - **NO Idempotency-Key** in load test (proves oversell prevention without idempotency masking)
    - Setup: Run LoadTestSeeder to generate 200 users with tokens in `storage/load_test_tokens.txt`
    - Create event with capacity=10
    - Execute: 200 concurrent POST requests (one per user, each with unique token)
    - **Strict Assertions** (no ambiguity):
      - exactly 10 responses are 201 Created
      - exactly 190 responses are 409 with code=EVENT_FULL
      - **exactly 0 responses with RESERVATION_EXISTS** (if any > 0, indicates bug - FAIL the test)
      - reserved_count = 10
      - COUNT(CONFIRMED reservations) = 10 (via consistency command)
    - **This is the CANONICAL authoritative proof of Zero Oversell**
    - _Requirements: 11.4_
  
  - [x] 19.2 Create k6 script (ALTERNATIVE - non-canonical)
    - Create `tests/load/k6_load_test.js`
    - Same scenario as shell script with per-VU tokens
    - Additional metrics: latency percentiles, throughput
    - **Note**: This is NOT the authoritative proof; use for advanced metrics only
    - _Requirements: 11.4_
  
  - [x] 19.3 Add load-test target to Makefile
    - `make load-test` runs `tests/load/load_test.sh`
    - `make load-test-seed` runs LoadTestSeeder first
    - Ensure README, Makefile, and all docs reference this canonical path
    - _Requirements: 12.3_

- [x] 20. Audit Logging
  - [x] 20.1 Configure audit log channel
    - Add 'audit' channel to config/logging.php
    - JSON format for production
    - **Redaction Policy**: The following fields MUST NEVER be logged:
      - `Authorization` header
      - `Cookie` header
      - `X-API-Key` header
      - Any field containing `token`, `password`, `secret`
    - Implement redaction in logging config or dedicated LogSanitizer middleware
    - _Requirements: 10.7, 10.8_
  
  - [x] 20.2 Add audit logging to ReservationService
    - Log reservation create with user_id, event_id, action
    - Log reservation cancel with same fields
    - _Requirements: 10.8_

- [x] 20.3 Add datetime/timezone documentation
  - Document in README: all datetimes stored in UTC
  - API accepts/returns ISO8601 format
  - Add APP_TIMEZONE=UTC to .env.example
  - _Requirements: 12.7_

- [x] 20.4 Add pagination limits
  - Set max perPage=100 for all paginated endpoints
  - Return 422 if perPage > 100 requested
  - _Requirements: 7.6 (API abuse prevention)_

- [x] 20.5 Add AUTH_ENABLED production guard
  - In AppServiceProvider::boot() or bootstrap, add assertion:
    ```php
    if (app()->environment('production') && !config('auth.enabled')) {
        throw new RuntimeException('AUTH_ENABLED must be true in production');
    }
    ```
  - This ensures misconfiguration causes fail-to-boot, not silent security hole
  - _Requirements: 8.8_

- [x] 21. Documentation
  - [x] 21.1 Create OpenAPI specification
    - Create `docs/openapi.yaml`
    - Document all endpoints with request/response schemas
    - Document all error codes
    - _Requirements: 15.1, 15.2, 15.3_
  
  - [x] 21.2 Create ARCHITECTURE.md
    - Explain technical decisions
    - Document concurrency control mechanism
    - Document alternative approaches considered
    - Correctness properties traceability table
    - _Requirements: 12.8_
  
  - [x] 21.3 Complete README.md
    - Overview section
    - Quick Start (Docker): `make up && make install`
    - Quick Start (Without Docker)
    - API Documentation summary
    - Running Tests: `make test`, `make test-concurrency`, `make test-concurrency-full`
    - Curl examples for ALL endpoints (copy-paste ready for reviewer)
    - CI badge
    - Known tradeoffs section
    - Out-of-scope section
    - _Requirements: 12.4, 12.5, 15.4_
  
  - [x] 21.4 Add `make demo` target
    - One-command verification: migrate, lint, stan, test, verify
    - _Requirements: 12.3_

- [x] 22. Final Checkpoint
  - All tests pass: `make test`
  - Lint passes: `make lint`
  - Static analysis passes: `make stan`
  - Docker starts cleanly: `make up`
  - Load test passes: `make load-test`
  - Consistency check passes: `php artisan reservations:verify-consistency`
  - Documentation is complete

- [ ] 23. Optional: Go Kubernetes Explorer
  - [ ] 23.1 Create Go project structure
    - Create `k8s-explorer/` directory
    - Initialize Go module
    - Create cmd/server/main.go
    - _Requirements: 14.1_
  
  - [ ] 23.2 Implement Kubernetes client
    - Support kubeconfig and in-cluster config
    - Create client wrapper
    - _Requirements: 14.2_
  
  - [ ] 23.3 Implement pods endpoint (MINIMUM REQUIRED)
    - GET /api/v1/namespaces/{ns}/pods
    - Return name, status, age
    - _Requirements: 14.3_
  
  - [ ] 23.4 Implement deployments endpoint (BONUS)
    - GET /api/v1/namespaces/{ns}/deployments/{name}
    - Return replicas, ready, unavailable
    - _Requirements: 14.4_
  
  - [ ] 23.5 Add error handling
    - Proper error responses
    - Timeout handling
    - _Requirements: 14.5_
  
  - [ ] 23.6 Create Go documentation
    - README with build/run instructions
    - Curl examples
    - _Requirements: 14.6_
  
  - [ ] 23.7 Optional: Dockerize Go service
    - Create Dockerfile
    - Add to docker-compose.yml
    - _Requirements: 14.7_

## Notes

- **Tasks 16.6 and 16.7 are [REQUIRED]** - ConcurrencyTest and DoubleCancelTest are mandatory for proving Zero Oversell. Without these passing, delivery is REJECTED.
- Task 8.4 (unit tests) is optional for faster MVP but recommended
- Each checkpoint ensures incremental validation before proceeding
- Property tests validate universal correctness properties from design document
- **Load test canonical path**: `tests/load/load_test.sh` - this is the CANONICAL authoritative proof
- **Tokens file canonical path**: `storage/load_test_tokens.txt`
- **k6 script** (`tests/load/k6_load_test.js`) is ALTERNATIVE for advanced metrics only (non-canonical)
- **Middleware order is critical**: RequestId → ForceJson → Idempotency → Throttle (see design.md)
- **CI must run ConcurrencyTest**: Use @group concurrency and docker-compose up before running
- The Go Kubernetes Explorer (Task 23) is entirely optional bonus work
  - Minimum: implement pods endpoint (23.3)
  - Bonus: implement deployments endpoint (23.4)
- All datetimes are stored in UTC and returned in ISO8601 format
- Idempotency applies ONLY to reservation creation endpoint
- **Security**: AUTH_ENABLED=false only allowed in testing/local environments (fail-to-boot in prod)

## Spec Lock Checklist

Before starting implementation, verify the spec is "locked" by running these checks:

### Patterns that MUST be zero (contradictions removed):
```bash
# NOTE: Ignore matches inside this checklist code block itself.
# We care about spec CONTENT, not the grep commands listed here.
# In all spec files (excluding this checklist):
grep -rn "HIGHLY RECOMMENDED" .kiro/specs/event-reservation-system/  # Must be 0
grep -rn "xargs -P" .kiro/specs/event-reservation-system/            # Must be 0
grep -rn "curl.*-o /dev/null" .kiro/specs/event-reservation-system/  # Must be 0
```

### Patterns that MUST be present (canonical definitions):
```bash
grep -rn "storage/load_test_tokens.txt" .kiro/specs/event-reservation-system/  # Must exist
grep -rn "tests/load/load_test.sh" .kiro/specs/event-reservation-system/       # Must exist
grep -rn "delivery is REJECTED" .kiro/specs/event-reservation-system/          # Must exist
grep -rn "RESERVATION_EXISTS_COUNT.*-ne 0" .kiro/specs/event-reservation-system/ # Must exist
```

### Single Source of Truth verification:
- Only ONE `### Shell Load Test Script (Canonical:` header in design.md
- Only ONE `## Notes` section in tasks.md
- 503 status code present in requirements.md HTTP status list

**If all checks pass: Spec is locked, implementation may begin.**
