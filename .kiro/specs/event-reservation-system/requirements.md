# Requirements Document

## Introduction

سیستم مدیریت رویداد و رزرو شرکت‌کنندگان - یک سرویس بکند با Laravel/PHP + MySQL + Redis.

**هدف اصلی**: کاربران بتوانند برای رویدادها رزرو کنند، با تضمین اینکه تعداد رزروهای نهایی هرگز از ظرفیت بیشتر نشود (Zero Oversell) - حتی در شرایط همزمانی شدید.

**Primary Invariant**: `events.reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')`

## Glossary

- **Event_Service**: سرویس مدیریت رویدادها (ایجاد، مشاهده، لیست)
- **Reservation_Service**: سرویس مدیریت رزروها (ثبت، مشاهده، لغو)
- **Capacity_Guard**: مکانیزم کنترل ظرفیت با عملیات اتمیک دیتابیس
- **Idempotency_Handler**: مکانیزم جلوگیری از رزرو تکراری با Idempotency-Key در Redis
- **Rate_Limiter**: محدودکننده نرخ درخواست با Redis
- **Event**: رویداد با ظرفیت مشخص و وضعیت PUBLISHED (در scope این چالش فقط PUBLISHED استفاده می‌شود)
- **Reservation**: رزرو کاربر برای رویداد با وضعیت CONFIRMED یا CANCELED
- **User**: کاربر احراز هویت شده سیستم

## Architecture Decisions (ADR Summary)

### ADR-1: One Reservation Record Per User/Event (مسیر A)
**تصمیم**: یک Unique Index ثابت روی `(event_id, user_id)` در جدول reservations.
**دلیل**: MySQL از partial unique index پشتیبانی نمی‌کند. این روش ساده‌ترین و محکم‌ترین راه برای enforce کردن "یک رزرو فعال" در سطح DB است.
**پیامد**: رزرو جدید = ایجاد رکورد جدید یا reactivate رکورد CANCELED موجود.

### ADR-2: Atomic Capacity Control in MySQL
**تصمیم**: استفاده از `UPDATE events SET reserved_count = reserved_count + 1 WHERE id = ? AND reserved_count < capacity` به جای Redis Lock.
**دلیل**: ساده‌تر، قابل اعتمادتر، و نیازی به مدیریت TTL/deadlock ندارد.
**Alternative**: Redis Distributed Lock به عنوان گزینه جایگزین در ARCHITECTURE.md مستند می‌شود ولی پیاده‌سازی نمی‌شود.

### ADR-3: Redis Usage - Rate Limiting + Idempotency
**تصمیم**: Redis برای دو کاربرد اصلی: Rate Limiting (per user) و Idempotency-Key storage.
**دلیل**: Rate limiting برای امنیت ضروری است. Idempotency برای جلوگیری از duplicate در retry شبکه.

### ADR-4: /me Endpoint Pattern
**تصمیم**: استفاده از `/api/v1/me/reservations` به جای `/api/v1/users/{id}/reservations`.
**دلیل**: جلوگیری از enumeration attack و ساده‌تر شدن authorization.

### ADR-5: Event Status Simplification
**تصمیم**: در scope این چالش، events فقط با status=PUBLISHED ایجاد می‌شوند. DRAFT/CANCELED برای توسعه آینده reserve شده‌اند.
**دلیل**: ساده‌سازی scope و جلوگیری از state بدون رفتار تعریف‌شده.

## Requirements

### Requirement 1: Event Management

**User Story:** As an administrator, I want to create and manage events with capacity limits, so that I can organize events with controlled attendance.

**Scope Note**: In this challenge scope, any authenticated user can create events. Role-based access control (admin role) is out of scope and may be added in future iterations.

#### Acceptance Criteria

1. WHEN an administrator sends a valid event creation request, THE Event_Service SHALL create a new event with title, description, starts_at, ends_at, and capacity fields
2. WHEN an event is created, THE Event_Service SHALL initialize reserved_count to 0 and status to PUBLISHED
3. THE Event_Service SHALL validate that starts_at is before ends_at
4. THE Event_Service SHALL validate that capacity is at least 1
5. WHEN a user requests the event list, THE Event_Service SHALL return paginated results
6. WHEN a user requests event details by ID, THE Event_Service SHALL return the event including current reserved_count and calculated remaining_capacity (capacity - reserved_count)
7. IF an event creation request contains invalid data, THEN THE Event_Service SHALL return a 422 error with detailed validation messages

### Requirement 2: Reservation Creation with Capacity Control (Critical - Zero Oversell)

**User Story:** As a user, I want to reserve a spot in an event, so that I can attend the event while being guaranteed the reservation won't exceed capacity.

#### Acceptance Criteria

1. WHEN a user submits a reservation request, THE Reservation_Service SHALL execute the following sequence:
   ```
   BEGIN TRANSACTION
   
   Step 1: SELECT id, status FROM reservations 
           WHERE event_id = ? AND user_id = ? 
           FOR UPDATE
   
   Step 2: IF record exists AND status = 'CONFIRMED' THEN
             ROLLBACK TRANSACTION
             RETURN 409 RESERVATION_EXISTS
           END IF
   
   Step 3: UPDATE events 
           SET reserved_count = reserved_count + 1 
           WHERE id = ? AND reserved_count < capacity AND status = 'PUBLISHED'
   
   Step 4: IF affected_rows = 0 THEN
             ROLLBACK TRANSACTION
             RETURN 409 EVENT_FULL
           END IF
   
   Step 5: IF record exists AND status = 'CANCELED' THEN
             -- Reactivate existing reservation
             UPDATE reservations 
             SET status = 'CONFIRMED', canceled_at = NULL 
             WHERE id = ?
           ELSE
             -- Create new reservation
             INSERT INTO reservations (event_id, user_id, status) 
             VALUES (?, ?, 'CONFIRMED')
           END IF
   
   COMMIT TRANSACTION
   RETURN 201 Created
   ```
   
   **Optimization Note**: By checking existing reservation status early (Step 1-2), we avoid unnecessary capacity increment for duplicate requests from the same user. This is both correct and efficient.

2. THE Capacity_Guard SHALL ensure reserved_count never exceeds capacity - this is the primary invariant

3. WHEN multiple concurrent requests arrive for the same event from different users, THE Capacity_Guard SHALL handle race conditions correctly - final reserved_count SHALL equal exactly the number of CONFIRMED reservations and never exceed capacity

4. THE project SHALL include a consistency verification command/test that asserts: `events.reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')` for all events

### Requirement 3: Idempotency Handling

**User Story:** As a system architect, I want reservation requests to be idempotent, so that client retries don't cause issues.

#### Acceptance Criteria

1. WHEN a reservation request includes an Idempotency-Key header, THE Idempotency_Handler SHALL check Redis for existing response

2. THE Idempotency_Handler SHALL use key format: `idempotency:{user_id}:reserve:{event_id}:{idempotency_key}` to prevent cross-event collision

3. IF the same Idempotency-Key was used before (within TTL), THEN THE Idempotency_Handler SHALL return the cached response (including original status code and body) without processing

4. WHEN a new Idempotency-Key is received, THE Idempotency_Handler SHALL store the response in Redis with 24-hour TTL only for terminal responses (201 Created, 409 Conflict, 422 Validation Error). Transient errors (500) SHALL NOT be cached.

5. THE cached response SHALL include: status_code, response_body, created_at

6. IF no Idempotency-Key header is provided, THEN THE Reservation_Service SHALL process normally without idempotency guarantee

7. THE Idempotency_Handler SHALL only apply to reservation creation endpoint (POST /events/{id}/reservations). Other endpoints (cancel, create event) do not use idempotency in current scope.

### Requirement 4: User Reservations View

**User Story:** As a user, I want to view my reservations, so that I can track which events I have registered for.

#### Acceptance Criteria

1. WHEN a user requests GET /api/v1/me/reservations, THE Reservation_Service SHALL return only reservations belonging to the authenticated user
2. THE Reservation_Service SHALL eager-load event details with each reservation to prevent N+1 queries
3. THE Reservation_Service SHALL return paginated results (default 15 per page)
4. THE Reservation_Service SHALL support optional status filter query parameter (?status=confirmed or ?status=canceled)

### Requirement 5: Reservation Cancellation (Anti-Double-Cancel)

**User Story:** As a user, I want to cancel my reservation, so that I can free up my spot for others if I can't attend.

#### Acceptance Criteria

1. WHEN a user requests cancellation, THE Reservation_Service SHALL first fetch the reservation to determine error type:
   ```
   SELECT id, user_id, status, event_id FROM reservations WHERE id = ?
   
   IF not found THEN RETURN 404 NOT_FOUND
   IF user_id != authenticated_user THEN RETURN 403 FORBIDDEN  
   IF status = 'CANCELED' THEN RETURN 409 ALREADY_CANCELED
   ```

2. WHEN the reservation is CONFIRMED and belongs to the user, THE Reservation_Service SHALL execute:
   ```
   BEGIN TRANSACTION
   
   UPDATE reservations 
   SET status = 'CANCELED', canceled_at = NOW() 
   WHERE id = ? AND status = 'CONFIRMED'
   
   IF affected_rows = 1 THEN
     UPDATE events 
     SET reserved_count = reserved_count - 1 
     WHERE id = ? AND reserved_count > 0
     
     IF decrement affected_rows = 0 THEN
       LOG CRITICAL "Inconsistency: cancel succeeded but decrement failed for event {id}"
       -- Still commit the cancel, but alert for investigation
     END IF
   ELSE
     -- Race condition: status changed between SELECT and UPDATE
     ROLLBACK TRANSACTION
     RETURN 409 ALREADY_CANCELED
   END IF
   
   COMMIT TRANSACTION
   RETURN 200 OK
   ```

3. THE decrement of reserved_count SHALL only occur when status actually transitions from CONFIRMED to CANCELED (prevents double-decrement on retry)

4. IF reserved_count is already 0 when decrement is attempted, THE decrement will not occur due to `reserved_count > 0` condition. This indicates data inconsistency and MUST be logged as CRITICAL for investigation. The unsigned column type also prevents underflow at database level.

### Requirement 6: Rate Limiting

**User Story:** As a system administrator, I want to limit request rates, so that the system is protected from abuse.

#### Acceptance Criteria

1. THE Rate_Limiter SHALL limit reservation creation (POST /events/{id}/reservations) to 10 requests per minute per authenticated user
2. THE Rate_Limiter SHALL limit reservation cancellation to 10 requests per minute per authenticated user
3. THE Rate_Limiter SHALL use Redis as backend storage via Laravel's RateLimiter
4. WHEN rate limit is exceeded, THE API SHALL return 429 with:
   - HTTP Header: Retry-After: {seconds}
   - Body: `{"success": false, "error": {"code": "RATE_LIMITED", "message": "...", "details": {"retry_after_seconds": N}}}`
5. THE Rate_Limiter SHALL apply lighter limits (60/min) to read endpoints (GET events, GET reservations)
6. Per-IP rate limiting is optional hardening and may be added in future iterations

### Requirement 7: API Design and Error Handling

**User Story:** As an API consumer, I want consistent and well-structured API responses, so that I can easily integrate with the service.

#### Acceptance Criteria

1. THE API SHALL use base path /api/v1 for all endpoints
2. THE API endpoints SHALL be:
   - POST /api/v1/events (create event - requires auth)
   - GET /api/v1/events (list events - public)
   - GET /api/v1/events/{id} (event details - public)
   - POST /api/v1/events/{id}/reservations (create reservation - requires auth)
   - GET /api/v1/me/reservations (user's reservations - requires auth)
   - POST /api/v1/reservations/{id}/cancel (cancel reservation - requires auth)
   - GET /api/v1/health (health check - public)

3. THE API SHALL return success responses: `{"success": true, "data": {...}, "meta": {...}, "request_id": "uuid"}`

4. THE API SHALL return error responses: `{"success": false, "error": {"code": "ERROR_CODE", "message": "Human readable", "details": {}}, "request_id": "uuid"}`

5. THE API SHALL use error codes: EVENT_NOT_FOUND, EVENT_FULL, RESERVATION_EXISTS, RESERVATION_NOT_FOUND, ALREADY_CANCELED, FORBIDDEN, VALIDATION_ERROR, UNAUTHORIZED, RATE_LIMITED, SERVICE_UNHEALTHY, INTERNAL_ERROR

6. THE API SHALL use HTTP status codes: 200 (OK), 201 (Created), 400 (Bad Request), 401 (Unauthorized), 403 (Forbidden), 404 (Not Found), 409 (Conflict), 422 (Validation Error), 429 (Rate Limited), 500 (Internal Error), 503 (Service Unavailable)

7. THE API SHALL NOT expose stack traces in production error responses

8. THE API SHALL include X-Request-ID header in all responses containing the request_id value

9. **Out of Scope**: GET /api/v1/events/{id}/reservations (admin listing of event's reservations) - reserved for future admin features

### Requirement 8: Authentication and Security

**User Story:** As a system administrator, I want secure API access, so that only authenticated users can make reservations.

#### Acceptance Criteria

1. THE API SHALL use Laravel Sanctum for token-based authentication
2. THE API SHALL require Bearer token for: POST /events, POST /events/{id}/reservations, GET /me/reservations, POST /reservations/{id}/cancel
3. THE API SHALL allow public access to: GET /events, GET /events/{id}, GET /health
4. THE Reservation_Service SHALL verify ownership before allowing cancellation (user can only cancel own reservations)
5. THE API SHALL validate all inputs using Laravel Form Requests with strict rules
6. THE API SHALL configure CORS to allow specified origins (configurable via CORS_ALLOWED_ORIGINS env)
7. THE project SHALL provide AUTH_ENABLED=true/false toggle in .env for testing convenience (when false, a test user is assumed)

8. THE AUTH_ENABLED=false mode SHALL only be allowed when APP_ENV is 'testing' or 'local'. In production, AUTH_ENABLED must be true and the application SHALL fail to boot if misconfigured.

### Requirement 9: Database Design

**User Story:** As a database administrator, I want an optimized schema, so that the system performs well and maintains data integrity.

#### Acceptance Criteria

1. THE events table SHALL have columns: id (bigint unsigned PK auto_increment), title (varchar 255), description (text nullable), starts_at (datetime), ends_at (datetime), capacity (int unsigned), reserved_count (int unsigned default 0), status (varchar 20 default 'PUBLISHED'), created_at, updated_at

2. THE reservations table SHALL have columns: id (bigint unsigned PK auto_increment), event_id (bigint unsigned FK), user_id (bigint unsigned FK), status (varchar 20 default 'CONFIRMED'), canceled_at (datetime nullable), created_at, updated_at

3. THE reservations table SHALL have UNIQUE INDEX `reservations_event_user_unique` on (event_id, user_id) to enforce one reservation per user per event at database level

4. THE events table SHALL have INDEX on (status, starts_at) for filtered listing queries

5. THE reservations table SHALL have INDEX on (user_id, status) for user's reservations query

6. THE reservations table SHALL have INDEX on (event_id, status) for consistency verification queries

7. THE database SHALL use InnoDB engine with foreign key constraints (reservations.event_id → events.id ON DELETE CASCADE, reservations.user_id → users.id ON DELETE CASCADE)

### Requirement 10: Health Monitoring and Observability

**User Story:** As a DevOps engineer, I want health checks and structured logging, so that I can monitor the system effectively.

#### Acceptance Criteria

1. THE GET /api/v1/health endpoint SHALL check MySQL connectivity via `SELECT 1`
2. THE GET /api/v1/health endpoint SHALL check Redis connectivity via `PING`
3. THE health endpoint SHALL return 200 with:
   ```json
   {"success": true, "data": {"status": "healthy", "services": {"mysql": "up", "redis": "up"}}, "request_id": "uuid"}
   ```
4. IF any service is unhealthy, THE health endpoint SHALL return 503 with:
   ```json
   {"success": false, "error": {"code": "SERVICE_UNHEALTHY", "message": "One or more services are down", "details": {"mysql": "up", "redis": "down"}}, "request_id": "uuid"}
   ```

5. THE API SHALL generate unique request_id (UUID v4) for each request via middleware
6. THE API SHALL include request_id in all log entries and response headers (X-Request-ID)
7. THE API SHALL output logs in JSON format when APP_ENV=production
8. THE Audit_Logger SHALL log reservation create/cancel events with: user_id, event_id, action, status, request_id, timestamp

### Requirement 11: Testing (Including Concurrency)

**User Story:** As a QA engineer, I want comprehensive tests including real concurrency tests, so that I can verify Zero Oversell guarantee.

#### Acceptance Criteria

1. THE test suite SHALL include unit tests for Reservation_Service and Capacity_Guard logic
2. THE test suite SHALL include feature tests for all API endpoints with various scenarios
3. THE test suite SHALL include a PHPUnit concurrency test using parallel HTTP requests

4. THE project SHALL include a load test script (`tests/load/load_test.sh` - canonical path) with:
   - Setup: Seed 200 test users with tokens, create event with capacity = 10
   - Execution: Send 200 concurrent POST /events/{id}/reservations requests (one per user)
   - Assertions:
     - Exactly 10 reservations have status = CONFIRMED
     - events.reserved_count = 10
     - Exactly (N - capacity) responses are 409 EVENT_FULL (where N=200, capacity=10, so 190 responses)
   - Teardown: Clean test data
   - **This is the authoritative proof of Zero Oversell guarantee**

5. THE test suite SHALL include test for same-user concurrent requests:
   - Same user sends 2 parallel requests for same event
   - Result: 1 success (201) + 1 RESERVATION_EXISTS (409)
   - reserved_count incremented by exactly 1

6. THE test suite SHALL include test for idempotency:
   - Send request with Idempotency-Key: "test-key-123"
   - Send same request again with same key
   - Result: Both return 201, only 1 reservation created

7. THE test suite SHALL include test for double-cancel:
   - Cancel same reservation twice
   - First returns 200, second returns 409 ALREADY_CANCELED
   - reserved_count decremented by exactly 1

8. THE test suite SHALL include consistency verification test:
   - After any test, verify: reserved_count == COUNT(CONFIRMED reservations) for all events

9. THE test harness SHALL seed N test users with tokens for load testing. When AUTH_ENABLED=false, synthetic X-Test-User-ID header may be used (strictly in test environment only).

### Requirement 12: Documentation and Deployment

**User Story:** As a developer, I want clear documentation and easy deployment, so that I can run and understand the project quickly.

#### Acceptance Criteria

1. THE docker-compose.yml SHALL include services: app (php-fpm 8.2+), nginx, mysql 8, redis 7
2. THE docker-compose.yml SHALL configure healthchecks for mysql (`mysqladmin ping`) and redis (`redis-cli ping`) with proper depends_on ordering using condition: service_healthy
3. THE Makefile SHALL include targets: up, down, build, test, lint, stan, migrate, seed, shell, load-test
4. THE README SHALL include sections: Overview, Architecture Decisions, Quick Start (Docker), Quick Start (Without Docker), API Documentation, Running Tests, Load Testing, Troubleshooting

5. THE README SHALL include curl examples for all endpoints with sample request/response

6. THE project SHALL include OpenAPI 3.0 specification file (docs/openapi.yaml) with all endpoints, request/response schemas, and error codes documented

7. THE project SHALL include .env.example with all required variables documented with comments

8. THE project SHALL include ARCHITECTURE.md explaining:
   - Technical decisions and rationale
   - Concurrency control mechanism
   - Alternative approaches considered (Redis Lock)
   - Consistency verification approach

### Requirement 13: Code Quality and CI

**User Story:** As a developer, I want automated quality checks, so that code quality is maintained.

#### Acceptance Criteria

1. THE code SHALL follow PSR-12 standards enforced by Laravel Pint
2. THE code SHALL pass PHPStan analysis at level 5
3. THE GitHub Actions workflow (.github/workflows/ci.yml) SHALL run: composer install, pint --test, phpstan analyse, phpunit
4. THE README SHALL display CI status badge at the top
5. THE code SHALL use Laravel patterns: Form Requests for validation, API Resources for response transformation, Service classes for business logic

### Requirement 14: Optional Go Kubernetes Explorer

**User Story:** As a bonus feature, I want a Go service for Kubernetes exploration, so that I can demonstrate multi-language capabilities.

#### Acceptance Criteria

1. WHERE the Go service is implemented, THE service SHALL be in a separate directory: /k8s-explorer
2. WHERE the Go service is implemented, THE service SHALL connect using kubeconfig file (KUBECONFIG env) or in-cluster config (auto-detected)
3. WHERE the Go service is implemented, THE service SHALL provide: GET /api/v1/namespaces/{ns}/pods returning:
   ```json
   {"pods": [{"name": "...", "status": "Running|Pending|...", "age": "2d3h"}]}
   ```
4. WHERE the Go service is implemented, THE service SHALL provide: GET /api/v1/namespaces/{ns}/deployments/{name} returning:
   ```json
   {"name": "...", "replicas": 3, "ready": 2, "unavailable": 1, "updated": 2}
   ```
5. WHERE the Go service is implemented, THE service SHALL return proper error responses:
   ```json
   {"error": {"code": "NAMESPACE_NOT_FOUND", "message": "..."}}
   ```
6. WHERE the Go service is implemented, THE service SHALL include README.md with: build instructions, run instructions (with kubeconfig), curl examples
7. WHERE the Go service is implemented, THE service MAY include Dockerfile and be added to docker-compose.yml
8. WHERE the Go service is implemented, THE GitHub Actions MAY include a separate job for Go build/test
