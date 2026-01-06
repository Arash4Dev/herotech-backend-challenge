# Architecture Document

> **Spec/Docs Version: v1.0 (locked)**

## Overview

سیستم مدیریت رویداد و رزرو شرکت‌کنندگان با تضمین **Zero Oversell**.

**Primary Invariant**: 
```
events.reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')
```

## Technology Stack

| Component | Version | Purpose |
|-----------|---------|---------|
| PHP | 8.2+ | Application runtime |
| Laravel | 11.x | Web framework |
| MySQL | 8.0 | Primary database with InnoDB transactions |
| Redis | 7.x | Rate limiting, idempotency cache |
| Nginx | 1.25+ | Reverse proxy |

## Architecture Layers

```
┌─────────────────────────────────────────────────────────────┐
│                      HTTP Layer                              │
│  Routes → Middleware → Controllers → Form Requests           │
├─────────────────────────────────────────────────────────────┤
│                    Application Layer                         │
│  Services (EventService, ReservationService)                 │
│  DTOs, API Resources                                         │
├─────────────────────────────────────────────────────────────┤
│                     Domain Layer                             │
│  Models (Event, Reservation, User)                           │
│  Enums (EventStatus, ReservationStatus)                      │
├─────────────────────────────────────────────────────────────┤
│                  Infrastructure Layer                        │
│  Eloquent ORM, Redis Cache                                   │
└─────────────────────────────────────────────────────────────┘
```

---

## Concurrency Control Design

### Reservation Flow (Critical Path)

```
BEGIN TRANSACTION

Step 1: SELECT id, status FROM reservations 
        WHERE event_id = ? AND user_id = ? 
        FOR UPDATE

Step 2: IF record exists AND status = 'CONFIRMED' THEN
          ROLLBACK → 409 RESERVATION_EXISTS
        END IF

Step 3: UPDATE events 
        SET reserved_count = reserved_count + 1 
        WHERE id = ? AND reserved_count < capacity AND status = 'PUBLISHED'

Step 4: IF affected_rows = 0 THEN
          ROLLBACK → 409 EVENT_FULL
        END IF

Step 5: IF record exists AND status = 'CANCELED' THEN
          UPDATE reservations SET status = 'CONFIRMED', canceled_at = NULL
        ELSE
          INSERT INTO reservations (event_id, user_id, status) VALUES (?, ?, 'CONFIRMED')
        END IF

COMMIT TRANSACTION → 201 Created
```

### Why This Works

1. **SELECT FOR UPDATE** - Row-level lock on existing reservation record
2. **Atomic UPDATE** - `reserved_count + 1 WHERE reserved_count < capacity` prevents oversell
3. **Single Transaction** - All-or-nothing guarantee
4. **Unique Constraint** - `(event_id, user_id)` as final safety net

### Cancellation Flow

```
BEGIN TRANSACTION

Step 1: SELECT id, user_id, status, event_id FROM reservations WHERE id = ?

Step 2: Validate ownership and status
        - IF not found → 404 RESERVATION_NOT_FOUND
        - IF user_id != auth_user → 403 FORBIDDEN
        - IF status = 'CANCELED' → 409 ALREADY_CANCELED

Step 3: UPDATE reservations 
        SET status = 'CANCELED', canceled_at = NOW() 
        WHERE id = ? AND status = 'CONFIRMED'

Step 4: IF affected_rows = 0 THEN
          ROLLBACK → 409 ALREADY_CANCELED (race condition)
        END IF

Step 5: UPDATE events 
        SET reserved_count = reserved_count - 1 
        WHERE id = ? AND reserved_count > 0

COMMIT TRANSACTION → 200 OK
```

### Deadlock Handling

MySQL deadlocks (error 1213) and lock timeouts (error 1205) are handled with bounded retry:
- Max 3 attempts
- Jitter backoff: 50-150ms, 100-300ms, 200-600ms

---

## Middleware Execution Order (Critical)

```
Request → RequestId → ForceJson → TestAuth → [per-route: auth:sanctum → idempotency → throttle]
```

| Order | Middleware | Rationale |
|-------|------------|-----------|
| 1 | RequestIdMiddleware | Generate request_id for logging |
| 2 | ForceJsonMiddleware | Ensure JSON responses |
| 3 | IdempotencyMiddleware | **Before Throttle** - replays don't consume rate limit |
| 4 | ThrottleMiddleware | Rate limiting |

**Why Idempotency before Throttle?**
- Cached replays should NOT count against rate limit
- Legitimate retries would otherwise be unfairly rate-limited

---

## Alternative Approaches Considered

### Redis Distributed Lock (Not Implemented)

```php
$lock = Cache::lock("event:{$eventId}:reservation", 10);
if ($lock->get()) {
    try {
        // Check capacity, create reservation
    } finally {
        $lock->release();
    }
}
```

**Why Not Used:**
- MySQL atomic UPDATE is simpler and more reliable
- No TTL management or deadlock concerns
- Works correctly in multi-node deployment without Redis cluster

---

## Correctness Properties & Test Traceability

### Invariants Table

| # | Invariant | Description | Evidence |
|---|-----------|-------------|----------|
| 1 | **Capacity Bound** | `reserved_count ≤ capacity` همیشه برقرار است | `ConcurrencyHttpTest::test_n_parallel_requests_exactly_capacity_succeed` |
| 2 | **Consistency** | `reserved_count == COUNT(CONFIRMED)` همیشه برقرار است | `VerifyConsistencyCommand` + `ConcurrencyHttpTest::test_consistency_invariant_after_concurrent_operations` |
| 3 | **Single Active** | هر کاربر حداکثر یک رزرو CONFIRMED در هر رویداد دارد | `ConcurrencyHttpTest::test_same_user_double_fire` |
| 4 | **Idempotency** | درخواست با Idempotency-Key یکسان، نتیجه یکسان می‌دهد | `ConcurrencyHttpTest::test_idempotency_with_concurrent_requests` |
| 5 | **Anti-Double-Decrement** | کنسل فقط یک بار reserved_count را کاهش می‌دهد | `ConcurrencyHttpTest::test_double_cancel_concurrent` |
| 6 | **Anti-Double-Cancel** | کنسل دوم خطای ALREADY_CANCELED می‌دهد | `DoubleCancelTest::test_double_cancel_sequential` |
| 7 | **Rate Limit** | بعد از 10 درخواست در دقیقه، 429 برگردانده می‌شود | `RateLimitTest::test_rate_limit_returns_429_after_exceeding_limit` |
| 8 | **Request ID Uniqueness** | هر درخواست request_id یکتا دارد، حتی در replay | `IdempotencyReplayTest::test_request_id_is_different_on_each_replay` |

### Test File Locations

| Test File | Path | Purpose |
|-----------|------|---------|
| ConcurrencyHttpTest | `tests/Feature/ConcurrencyHttpTest.php` | TRUE parallel HTTP tests (Guzzle Pool) |
| DoubleCancelTest | `tests/Feature/DoubleCancelTest.php` | Sequential cancel tests |
| RateLimitTest | `tests/Feature/RateLimitTest.php` | Rate limiting verification |
| IdempotencyReplayTest | `tests/Feature/IdempotencyReplayTest.php` | Idempotency behavior |
| VerifyConsistencyCommand | `app/Console/Commands/VerifyConsistencyCommand.php` | Consistency check command |

### Zero Oversell Proof

**Authoritative Test**: `make test-concurrency-full` (N=200 users)

| Metric | Expected Value |
|--------|----------------|
| 201 Created | 10 |
| 409 EVENT_FULL | 190 |
| 409 RESERVATION_EXISTS | 0 |
| reserved_count | 10 |
| COUNT(CONFIRMED) | 10 |

**Command**: 
```bash
docker compose exec -e CONCURRENCY_TEST_USERS=200 app ./vendor/bin/phpunit --configuration=phpunit-concurrency.xml
```

---

## Database Design

### Events Table

```sql
CREATE TABLE events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    description TEXT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    reserved_count INT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'PUBLISHED',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    
    INDEX idx_events_status_starts (status, starts_at),
    CONSTRAINT chk_events_capacity CHECK (capacity >= 1),
    CONSTRAINT chk_events_dates CHECK (starts_at < ends_at),
    CONSTRAINT chk_events_reserved CHECK (reserved_count <= capacity)
);
```

### Reservations Table

```sql
CREATE TABLE reservations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'CONFIRMED',
    canceled_at DATETIME NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    
    UNIQUE INDEX reservations_event_user_unique (event_id, user_id),
    INDEX idx_reservations_user_status (user_id, status),
    INDEX idx_reservations_event_status (event_id, status),
    
    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
```

---

## Idempotency Design

### Redis Key Structure

```
Key:    idempotency:{user_id}:reserve:{event_id}:{idempotency_key}
Value:  JSON { "status_code": 201, "body": {...}, "created_at": "..." }
TTL:    86400 seconds (24 hours)
```

### Scope

- **Supported**: `POST /events/{id}/reservations` only
- **Not Supported**: Cancel, Create Event, other endpoints

### Cacheable Responses

| Status Code | Cached | Reason |
|-------------|--------|--------|
| 201 Created | ✅ Yes | Success - prevent duplicate creation |
| 409 Conflict | ✅ Yes | Terminal error - same result on retry |
| 422 Validation | ✅ Yes | Terminal error - input won't change |
| 500 Internal | ❌ No | Transient - may succeed on retry |
| 429 Rate Limited | ❌ No | Transient - will succeed later |

---

## Rate Limiting

| Endpoint | Limit | Key |
|----------|-------|-----|
| POST /events/{id}/reservations | 10/min | user_id |
| POST /reservations/{id}/cancel | 10/min | user_id |
| GET endpoints | 60/min | user_id |

---

## Known Tradeoffs

| Decision | Tradeoff | Rationale |
|----------|----------|-----------|
| SQLite for unit tests | Some MySQL constraints enforced via service layer | Fast test execution |
| MySQL for concurrency tests | Slower but accurate | Tests real locking behavior |
| Per-user rate limiting only | No per-IP protection | Simplicity, out of scope |
| Lifecycle ساده (PUBLISHED/CANCELED) | بدون DRAFT/ARCHIVED و مدیریت چرخه‌عمر پیشرفته | محدودیت دامنه چالش |

---

## Out of Scope

| Feature | Status | Notes |
|---------|--------|-------|
| Role-based access control (RBAC) | Out of scope | Any authenticated user can create events |
| Event status lifecycle | Out of scope | Only PUBLISHED status used |
| Per-IP rate limiting | Out of scope | Only per-user implemented |
| Payment integration | Out of scope | Not in requirements |
| Event search/filtering | Out of scope | Basic listing only |
| Admin dashboard | Out of scope | API only |

---

## Consistency Verification

### Manual Check

```bash
php artisan reservations:verify-consistency
```

### Via Makefile

```bash
make verify
```

### Expected Output

```
Starting consistency verification...
✓ All N events are consistent.
```

Exit code 0 = consistent, non-zero = inconsistency detected.
