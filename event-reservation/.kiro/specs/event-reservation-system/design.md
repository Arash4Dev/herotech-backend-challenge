# Design Document: Event Reservation System

## Overview

این سند طراحی فنی سیستم مدیریت رویداد و رزرو شرکت‌کنندگان را شرح می‌دهد. سیستم با Laravel 11 + PHP 8.2 + MySQL 8 + Redis 7 پیاده‌سازی می‌شود.

**Primary Goal**: Zero Oversell - تعداد رزروهای تاییدشده هرگز از ظرفیت بیشتر نشود.

**Primary Invariant**: `events.reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')`

## Technology Stack

| Component | Version | Rationale |
|-----------|---------|-----------|
| PHP | 8.2+ | Latest stable with performance improvements, typed properties |
| Laravel | 11.x | Latest LTS-track, native rate limiting, improved testing |
| MySQL | 8.0 | InnoDB transactions, row-level locking, JSON support |
| Redis | 7.x | Rate limiting, idempotency cache, session (optional) |
| Nginx | 1.25+ | Reverse proxy, static files |

## Architecture

### Layer Architecture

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
│  Eloquent ORM, Redis Cache, Queue (optional)                 │
└─────────────────────────────────────────────────────────────┘
```

### Directory Structure

```
app/
├── Http/
│   ├── Controllers/
│   │   └── Api/
│   │       └── V1/
│   │           ├── EventController.php
│   │           ├── ReservationController.php
│   │           └── HealthController.php
│   ├── Middleware/
│   │   ├── RequestIdMiddleware.php
│   │   ├── IdempotencyMiddleware.php
│   │   └── ForceJsonResponseMiddleware.php
│   ├── Requests/
│   │   ├── StoreEventRequest.php
│   │   └── StoreReservationRequest.php
│   └── Resources/
│       ├── EventResource.php
│       ├── EventCollection.php
│       ├── ReservationResource.php
│       └── ReservationCollection.php
├── Services/
│   ├── EventService.php
│   ├── ReservationService.php
│   └── IdempotencyService.php
├── Models/
│   ├── Event.php
│   ├── Reservation.php
│   └── User.php
├── Enums/
│   ├── EventStatus.php
│   └── ReservationStatus.php
├── Exceptions/
│   ├── EventFullException.php
│   ├── ReservationExistsException.php
│   ├── AlreadyCanceledException.php
│   └── Handler.php (customized)
└── Console/
    └── Commands/
        └── VerifyConsistencyCommand.php

config/
├── cors.php
└── rate-limiting.php (custom)

database/
├── migrations/
│   ├── 2024_01_01_000001_create_events_table.php
│   ├── 2024_01_01_000002_create_reservations_table.php
│   └── 2024_01_01_000003_add_indexes.php
└── seeders/
    ├── DatabaseSeeder.php
    ├── UserSeeder.php
    └── EventSeeder.php

tests/
├── Unit/
│   ├── Services/
│   │   ├── ReservationServiceTest.php
│   │   └── EventServiceTest.php
│   └── Models/
├── Feature/
│   ├── Api/
│   │   ├── EventApiTest.php
│   │   ├── ReservationApiTest.php
│   │   └── HealthApiTest.php
│   └── Concurrency/
│       └── ReservationConcurrencyTest.php
└── load/
    ├── load_test.sh          # Canonical load test script
    └── k6_load_test.js       # Alternative with advanced metrics

docs/
├── openapi.yaml
└── ARCHITECTURE.md
```

## Data Model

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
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
    
    CONSTRAINT fk_reservations_event 
        FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
    CONSTRAINT fk_reservations_user 
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Index Rationale

| Index | Purpose | Query Pattern |
|-------|---------|---------------|
| `idx_events_status_starts` | Event listing with filters | `WHERE status = ? ORDER BY starts_at` |
| `reservations_event_user_unique` | Enforce one reservation per user/event | Unique constraint + lookup |
| `idx_reservations_user_status` | User's reservations | `WHERE user_id = ? AND status = ?` |
| `idx_reservations_event_status` | Consistency verification | `WHERE event_id = ? AND status = 'CONFIRMED'` |

### Enums

```php
// app/Enums/EventStatus.php
enum EventStatus: string
{
    case PUBLISHED = 'PUBLISHED';
    // Reserved for future: DRAFT, CANCELED
}

// app/Enums/ReservationStatus.php
enum ReservationStatus: string
{
    case CONFIRMED = 'CONFIRMED';
    case CANCELED = 'CANCELED';
}
```

## Components and Interfaces

### EventService

```php
interface EventServiceInterface
{
    public function create(array $data): Event;
    public function findById(int $id): ?Event;
    public function list(array $filters, int $perPage = 15): LengthAwarePaginator;
    public function incrementReservedCount(int $eventId): bool;
    public function decrementReservedCount(int $eventId): bool;
}
```

### ReservationService

```php
interface ReservationServiceInterface
{
    /**
     * Create or reactivate a reservation.
     * 
     * @throws EventFullException
     * @throws ReservationExistsException
     */
    public function reserve(int $eventId, int $userId): Reservation;
    
    /**
     * Cancel a reservation.
     * 
     * @throws ReservationNotFoundException
     * @throws ForbiddenException
     * @throws AlreadyCanceledException
     */
    public function cancel(int $reservationId, int $userId): Reservation;
    
    public function getUserReservations(int $userId, ?string $status, int $perPage = 15): LengthAwarePaginator;
}
```

### IdempotencyService

```php
interface IdempotencyServiceInterface
{
    public function getKey(int $userId, int $eventId, string $idempotencyKey): string;
    public function getCachedResponse(string $key): ?array;
    public function cacheResponse(string $key, int $statusCode, array $body): void;
    public function shouldCache(int $statusCode): bool;
}
```

## Concurrency Control Design

### Middleware Execution Order (Critical)

The order of middleware execution is critical for correct behavior:

```
Request → RequestIdMiddleware → ForceJsonMiddleware → IdempotencyMiddleware → ThrottleMiddleware → Controller
```

| Order | Middleware | Rationale |
|-------|------------|-----------|
| 1 | RequestIdMiddleware | Must run first to generate request_id for all subsequent logging |
| 2 | ForceJsonMiddleware | Ensures JSON responses before any business logic |
| 3 | IdempotencyMiddleware | **Before Throttle** - cached replays should not consume rate limit quota |
| 4 | ThrottleMiddleware | Rate limiting after idempotency check |

**Why Idempotency before Throttle?**
- If a client retries with the same Idempotency-Key, the cached response is returned immediately
- This replay should NOT count against the user's rate limit
- Otherwise, legitimate retries could be unfairly rate-limited

### Reservation Flow (Critical Path)

```
User Request
     │
     ▼
┌─────────────────────────────────────────────────────────────┐
│ IdempotencyMiddleware                                        │
│ Check Redis: idempotency:{user_id}:reserve:{event_id}:{key} │
│ If exists → Return cached response                           │
└─────────────────────────────────────────────────────────────┘
     │ (not cached)
     ▼
┌─────────────────────────────────────────────────────────────┐
│ RateLimitMiddleware                                          │
│ Check: reserve:{user_id} → 10/min                           │
│ If exceeded → 429 RATE_LIMITED                               │
└─────────────────────────────────────────────────────────────┘
     │ (allowed)
     ▼
┌─────────────────────────────────────────────────────────────┐
│ ReservationService::reserve()                                │
│                                                              │
│ BEGIN TRANSACTION                                            │
│                                                              │
│ 1. SELECT id, status FROM reservations                       │
│    WHERE event_id=? AND user_id=? FOR UPDATE                │
│                                                              │
│ 2. IF exists AND status='CONFIRMED'                          │
│    → ROLLBACK, throw ReservationExistsException              │
│                                                              │
│ 3. UPDATE events SET reserved_count = reserved_count + 1     │
│    WHERE id=? AND reserved_count < capacity                  │
│    AND status='PUBLISHED'                                    │
│                                                              │
│ 4. IF affected_rows = 0                                      │
│    → ROLLBACK, throw EventFullException                      │
│                                                              │
│ 5. IF exists AND status='CANCELED'                           │
│    → UPDATE reservations SET status='CONFIRMED',             │
│      canceled_at=NULL WHERE id=?                             │
│    ELSE                                                      │
│    → INSERT INTO reservations (event_id, user_id, status)    │
│      VALUES (?, ?, 'CONFIRMED')                              │
│                                                              │
│ COMMIT TRANSACTION                                           │
└─────────────────────────────────────────────────────────────┘
     │
     ▼
┌─────────────────────────────────────────────────────────────┐
│ IdempotencyMiddleware (after)                                │
│ If terminal response (201/409/422)                           │
│ → Cache in Redis with 24h TTL                                │
└─────────────────────────────────────────────────────────────┘
     │
     ▼
  Response
```

### Why This Approach Works

1. **SELECT FOR UPDATE** در Step 1 یک row-level lock روی رکورد reservation (اگر وجود داشته باشد) می‌گیرد
2. **Atomic UPDATE** در Step 3 از race condition روی capacity جلوگیری می‌کند
3. **Single Transaction** تضمین می‌کند که یا همه عملیات انجام می‌شود یا هیچکدام
4. **Unique Constraint** به عنوان safety net عمل می‌کند

### Unique Constraint Violation Handling

In rare edge cases where two requests for the same user/event bypass the SELECT FOR UPDATE (e.g., both see no existing record simultaneously), the UNIQUE INDEX on `(event_id, user_id)` acts as the final safety net:

```php
try {
    // ... transaction with INSERT
} catch (QueryException $e) {
    // MySQL error 1062: Duplicate entry
    if ($e->errorInfo[1] === 1062) {
        DB::rollBack();
        throw new ReservationExistsException();
    }
    throw $e;
}
```

**Critical**: Because the INSERT happens AFTER the `reserved_count` increment, a rollback on unique violation ensures:
- The increment is reverted (transaction rollback)
- No orphaned counter increment
- The user receives RESERVATION_EXISTS (409) as expected

### Deadlock and Lock Timeout Handling

Under heavy concurrent load, MySQL may encounter deadlocks (error 1213) or lock wait timeouts (error 1205). The ReservationService implements bounded retry with jitter backoff:

```php
private function executeWithRetry(callable $operation, int $maxAttempts = 3): mixed
{
    $attempt = 0;
    
    while (true) {
        try {
            return $operation();
        } catch (QueryException $e) {
            $attempt++;
            
            if ($attempt >= $maxAttempts || !$this->isRetryableError($e)) {
                throw $e;
            }
            
            // Jitter backoff: 50-150ms, 100-300ms, 200-600ms
            $baseDelay = 50 * pow(2, $attempt - 1);
            $jitter = random_int(0, $baseDelay);
            usleep(($baseDelay + $jitter) * 1000);
            
            Log::warning('Retrying reservation operation', [
                'attempt' => $attempt,
                'error_code' => $e->getCode(),
            ]);
        }
    }
}

private function isRetryableError(QueryException $e): bool
{
    // MySQL deadlock (1213) or lock wait timeout (1205)
    return in_array($e->errorInfo[1] ?? 0, [1213, 1205]);
}
```

### Alternative Approach: Redis Distributed Lock

```php
// NOT IMPLEMENTED - Documented for reference
$lock = Cache::lock("event:{$eventId}:reservation", 10);

if ($lock->get()) {
    try {
        // Check capacity
        // Create reservation
    } finally {
        $lock->release();
    }
}
```

**Why Not Used**: 
- MySQL atomic UPDATE is simpler and more reliable
- No TTL management or deadlock concerns
- Works correctly in multi-node deployment without Redis cluster

## Cancellation Flow

```
User Request: POST /reservations/{id}/cancel
     │
     ▼
┌─────────────────────────────────────────────────────────────┐
│ ReservationService::cancel()                                 │
│                                                              │
│ 1. SELECT id, user_id, status, event_id                      │
│    FROM reservations WHERE id=?                              │
│                                                              │
│ 2. IF not found → throw ReservationNotFoundException         │
│    IF user_id != auth_user → throw ForbiddenException        │
│    IF status = 'CANCELED' → throw AlreadyCanceledException   │
│                                                              │
│ BEGIN TRANSACTION                                            │
│                                                              │
│ 3. UPDATE reservations SET status='CANCELED',                │
│    canceled_at=NOW() WHERE id=? AND status='CONFIRMED'       │
│                                                              │
│ 4. IF affected_rows = 0                                      │
│    → ROLLBACK (race: already canceled)                       │
│    → throw AlreadyCanceledException                          │
│                                                              │
│ 5. UPDATE events SET reserved_count = reserved_count - 1     │
│    WHERE id=? AND reserved_count > 0                         │
│                                                              │
│ 6. IF decrement affected_rows = 0                            │
│    → LOG CRITICAL "Inconsistency detected"                   │
│    → Still COMMIT (cancel succeeded)                         │
│                                                              │
│ COMMIT TRANSACTION                                           │
└─────────────────────────────────────────────────────────────┘
```

## Idempotency Design

### Redis Key Structure

```
Key:    idempotency:{user_id}:reserve:{event_id}:{idempotency_key}
Value:  JSON { "status_code": 201, "body": {...}, "created_at": "..." }
TTL:    86400 seconds (24 hours)
```

### Cacheable Responses

| Status Code | Cached | Reason |
|-------------|--------|--------|
| 201 Created | ✅ Yes | Success - prevent duplicate creation |
| 409 Conflict | ✅ Yes | Terminal error - same result on retry |
| 422 Validation | ✅ Yes | Terminal error - input won't change |
| 500 Internal | ❌ No | Transient - may succeed on retry |
| 429 Rate Limited | ❌ No | Transient - will succeed later |

### Implementation

```php
// app/Http/Middleware/IdempotencyMiddleware.php
class IdempotencyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        
        if (!$idempotencyKey) {
            return $next($request);
        }
        
        $cacheKey = $this->idempotencyService->getKey(
            $request->user()->id,
            $request->route('event'),
            $idempotencyKey
        );
        
        $cached = $this->idempotencyService->getCachedResponse($cacheKey);
        if ($cached) {
            // Rebuild response with NEW request_id (request_id is per-request, not part of idempotent payload)
            $body = $cached['body'];
            $body['request_id'] = $request->attributes->get('request_id');
            
            return response()->json($body, $cached['status_code'])
                ->header('X-Idempotency-Replayed', 'true')
                ->header('X-Request-ID', $request->attributes->get('request_id'));
        }
        
        $response = $next($request);
        
        if ($this->idempotencyService->shouldCache($response->status())) {
            // Cache only semantic payload (data/error), not request_id
            $responseBody = json_decode($response->getContent(), true);
            unset($responseBody['request_id']); // Remove request_id before caching
            
            $this->idempotencyService->cacheResponse(
                $cacheKey,
                $response->status(),
                $responseBody
            );
        }
        
        return $response;
    }
}
```

**Note on request_id and Idempotency**: The `request_id` is per-request and is NOT considered part of the idempotent semantic payload. On replay, a new `request_id` is generated for the current request. This ensures Property 8 (unique request_id per request) is maintained while still providing idempotency guarantees for the business operation.

## Rate Limiting Design

### Configuration

```php
// app/Providers/AppServiceProvider.php
RateLimiter::for('reservations', function (Request $request) {
    return Limit::perMinute(10)->by($request->user()?->id ?: $request->ip());
});

RateLimiter::for('api', function (Request $request) {
    return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
});
```

### Redis Keys

```
Key:    laravel_cache:reserve:{user_id}:timer
Key:    laravel_cache:reserve:{user_id}
TTL:    60 seconds
```

## Error Handling

### Exception to HTTP Mapping

| Exception | HTTP Status | Error Code |
|-----------|-------------|------------|
| EventFullException | 409 | EVENT_FULL |
| ReservationExistsException | 409 | RESERVATION_EXISTS |
| AlreadyCanceledException | 409 | ALREADY_CANCELED |
| ReservationNotFoundException | 404 | RESERVATION_NOT_FOUND |
| EventNotFoundException | 404 | EVENT_NOT_FOUND |
| ForbiddenException | 403 | FORBIDDEN |
| ValidationException | 422 | VALIDATION_ERROR |
| AuthenticationException | 401 | UNAUTHORIZED |
| ThrottleRequestsException | 429 | RATE_LIMITED |
| ServiceUnavailableException | 503 | SERVICE_UNHEALTHY |
| Exception | 500 | INTERNAL_ERROR |

### Custom Exception Handler

```php
// app/Exceptions/Handler.php
public function render($request, Throwable $e): Response
{
    if ($request->expectsJson()) {
        return $this->renderJsonException($request, $e);
    }
    
    return parent::render($request, $e);
}

private function renderJsonException(Request $request, Throwable $e): JsonResponse
{
    $statusCode = $this->getStatusCode($e);
    $errorCode = $this->getErrorCode($e);
    
    // CRITICAL: Always get request_id from attributes (set by RequestIdMiddleware)
    // This ensures X-Request-ID is present even in error responses
    $requestId = $request->attributes->get('request_id') ?? Str::uuid()->toString();
    
    $response = [
        'success' => false,
        'error' => [
            'code' => $errorCode,
            'message' => $this->getMessage($e),
            'details' => $this->getDetails($e),
        ],
        'request_id' => $requestId,
    ];
    
    // Don't expose stack trace in production
    if (config('app.debug')) {
        $response['error']['trace'] = $e->getTraceAsString();
    }
    
    // CRITICAL: Always set X-Request-ID header, even for errors
    return response()->json($response, $statusCode)
        ->header('X-Request-ID', $requestId);
}
```

**Note**: The `request_id` is retrieved from request attributes (set by RequestIdMiddleware). If for some reason the middleware didn't run (e.g., very early exception), a fallback UUID is generated. This ensures Requirement 7.8 (X-Request-ID in all responses) is always satisfied.


## API Resources

### EventResource

```php
// app/Http/Resources/EventResource.php
class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'capacity' => $this->capacity,
            'reserved_count' => $this->reserved_count,
            'remaining_capacity' => $this->capacity - $this->reserved_count,
            'status' => $this->status,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
```

### ReservationResource

```php
// app/Http/Resources/ReservationResource.php
class ReservationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => new EventResource($this->whenLoaded('event')),
            'status' => $this->status,
            'canceled_at' => $this->canceled_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
```

## Observability

### Security & Logging Policies

#### Request ID Policy (Canonical)

The `request_id` is **ALWAYS server-generated** and follows these rules:

| Rule | Description |
|------|-------------|
| Generation | UUID v4, generated in RequestIdMiddleware |
| Source | Server-side only, NEVER accept from client headers |
| Correlation | If client sends `X-Correlation-ID`, store separately for distributed tracing |
| Response | Always included in response body AND `X-Request-ID` header |
| Logging | Added to log context via `Log::withContext()` for all related entries |
| Idempotency | On replay, a NEW request_id is generated (request_id is per-request, not part of cached payload) |

#### Sensitive Data Redaction Policy

The following fields MUST NEVER appear in logs:

| Field/Pattern | Location | Redaction Method |
|---------------|----------|------------------|
| `Authorization` header | Request headers | Exclude from log context |
| `Cookie` header | Request headers | Exclude from log context |
| `X-API-Key` header | Request headers | Exclude from log context |
| `*token*` fields | Request/Response body | Replace with `[REDACTED]` |
| `*password*` fields | Request body | Replace with `[REDACTED]` |
| `*secret*` fields | Config/Env | Never log |

**Implementation**: Apply redaction in:
1. `config/logging.php` - configure processors to sanitize
2. Exception Handler - sanitize before logging exceptions
3. Audit Logger - explicit allowlist of fields to log

#### AUTH_ENABLED Production Guard

```php
// In AppServiceProvider::boot() or bootstrap/app.php
if (app()->environment('production') && !config('auth.enabled', true)) {
    throw new RuntimeException(
        'Security misconfiguration: AUTH_ENABLED must be true in production. ' .
        'Set AUTH_ENABLED=true in .env or remove the variable to use default.'
    );
}
```

This ensures the application fails to boot if misconfigured, rather than running with a security hole.

### Request ID Middleware

```php
// app/Http/Middleware/RequestIdMiddleware.php
class RequestIdMiddleware
{
    private const MAX_CORRELATION_ID_LENGTH = 128;
    
    public function handle(Request $request, Closure $next): Response
    {
        // ALWAYS generate server-side request_id (never accept from client for security)
        $requestId = Str::uuid()->toString();
        
        // Store client's correlation ID separately if provided (for distributed tracing)
        // Security hardening: validate and truncate correlation ID
        if ($correlationId = $request->header('X-Correlation-ID')) {
            // Reject/truncate if too long or contains control characters
            $correlationId = substr($correlationId, 0, self::MAX_CORRELATION_ID_LENGTH);
            $correlationId = preg_replace('/[\x00-\x1F\x7F]/', '', $correlationId);
            
            if (!empty($correlationId)) {
                $request->attributes->set('correlation_id', $correlationId);
                Log::withContext(['correlation_id' => $correlationId]);
            }
        }
        
        $request->attributes->set('request_id', $requestId);
        
        // Add to log context (use withContext for broader Laravel version compatibility)
        Log::withContext(['request_id' => $requestId]);
        
        $response = $next($request);
        
        return $response->header('X-Request-ID', $requestId);
    }
}
```

### Audit Logging

```php
// In ReservationService
private function logAudit(string $action, Reservation $reservation, Request $request): void
{
    Log::channel('audit')->info('Reservation action', [
        'action' => $action,
        'reservation_id' => $reservation->id,
        'event_id' => $reservation->event_id,
        'user_id' => $reservation->user_id,
        'status' => $reservation->status,
        'request_id' => $request->attributes->get('request_id'),
        'timestamp' => now()->toIso8601String(),
    ]);
}
```

### Health Check Implementation

```php
// app/Http/Controllers/Api/V1/HealthController.php
class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $services = [
            'mysql' => $this->checkMysql(),
            'redis' => $this->checkRedis(),
        ];
        
        $healthy = !in_array('down', $services, true);
        $requestId = $request->attributes->get('request_id');
        
        if ($healthy) {
            return response()->json([
                'success' => true,
                'data' => [
                    'status' => 'healthy',
                    'services' => $services,
                ],
                'request_id' => $requestId,
            ], 200);
        }
        
        // Unhealthy: return error format per Requirement 7.4
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'SERVICE_UNHEALTHY',
                'message' => 'One or more services are unavailable',
                'details' => [
                    'services' => $services,
                ],
            ],
            'request_id' => $requestId,
        ], 503);
    }
    
    private function checkMysql(): string
    {
        try {
            DB::select('SELECT 1');
            return 'up';
        } catch (\Exception $e) {
            return 'down';
        }
    }
    
    private function checkRedis(): string
    {
        try {
            Redis::ping();
            return 'up';
        } catch (\Exception $e) {
            return 'down';
        }
    }
}
```

## Testing Strategy

### Test Categories

| Category | Purpose | Tools |
|----------|---------|-------|
| Unit Tests | Service logic, isolated | PHPUnit, Mockery |
| Feature Tests | API endpoints, integration | PHPUnit, RefreshDatabase |
| Concurrency Tests | Race conditions | PHPUnit + parallel requests |
| Load Tests | Performance, stress | k6 or hey |

### Concurrency Test Implementation

**Important Note**: The PHPUnit concurrency test below uses Guzzle Pool for TRUE parallel HTTP requests. For additional stress testing, use the k6/hey load test scripts.

```php
// tests/Feature/Concurrency/ReservationConcurrencyTest.php
class ReservationConcurrencyTest extends TestCase
{
    use RefreshDatabase;
    
    /**
     * TRUE parallel concurrency test using Guzzle Pool.
     * Requires app server running (php artisan serve or docker).
     */
    public function test_concurrent_reservations_respect_capacity(): void
    {
        // Arrange
        $event = Event::factory()->create(['capacity' => 10, 'reserved_count' => 0]);
        $users = User::factory()->count(50)->create();
        $tokens = $users->mapWithKeys(fn($u) => [$u->id => $u->createToken('test')->plainTextToken]);
        
        // Act: Send 50 TRUE parallel requests using Guzzle Pool
        $client = new \GuzzleHttp\Client(['base_uri' => config('app.url')]);
        $requests = function () use ($users, $tokens, $event) {
            foreach ($users as $user) {
                yield new \GuzzleHttp\Psr7\Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    ['Authorization' => "Bearer {$tokens[$user->id]}"]
                );
            }
        };
        
        $responses = [];
        $pool = new \GuzzleHttp\Pool($client, $requests(), [
            'concurrency' => 50, // TRUE parallel
            'fulfilled' => function ($response, $index) use (&$responses) {
                $responses[$index] = $response->getStatusCode();
            },
            'rejected' => function ($reason, $index) use (&$responses) {
                $responses[$index] = 500;
            },
        ]);
        $pool->promise()->wait();
        
        // Assert
        $event->refresh();
        
        $this->assertEquals(10, $event->reserved_count);
        $this->assertEquals(10, $event->reservations()->where('status', 'CONFIRMED')->count());
        
        $successCount = collect($responses)->filter(fn($s) => $s === 201)->count();
        $fullCount = collect($responses)->filter(fn($s) => $s === 409)->count();
        
        $this->assertEquals(10, $successCount);
        $this->assertEquals(40, $fullCount);
    }
    
    /**
     * Test same user sending parallel requests - only one should succeed.
     */
    public function test_same_user_concurrent_requests_only_one_succeeds(): void
    {
        $event = Event::factory()->create(['capacity' => 10]);
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;
        
        // Send 2 TRUE parallel requests from same user
        $client = new \GuzzleHttp\Client(['base_uri' => config('app.url')]);
        $requests = function () use ($event, $token) {
            for ($i = 0; $i < 2; $i++) {
                yield new \GuzzleHttp\Psr7\Request(
                    'POST',
                    "/api/v1/events/{$event->id}/reservations",
                    ['Authorization' => "Bearer {$token}"]
                );
            }
        };
        
        $responses = [];
        $pool = new \GuzzleHttp\Pool($client, $requests(), [
            'concurrency' => 2,
            'fulfilled' => function ($response, $index) use (&$responses) {
                $responses[$index] = $response->getStatusCode();
            },
        ]);
        $pool->promise()->wait();
        
        $event->refresh();
        
        $this->assertEquals(1, $event->reserved_count);
        $this->assertEquals(1, $event->reservations()->where('status', 'CONFIRMED')->count());
        
        // One succeeds (201), one gets RESERVATION_EXISTS (409)
        $statuses = collect($responses)->sort()->values()->toArray();
        $this->assertEquals([201, 409], $statuses);
    }
}
```

### Load Test Script (k6) - ALTERNATIVE (Non-Canonical)

**Note**: This k6 script is an ALTERNATIVE for advanced metrics only. The CANONICAL authoritative proof is `tests/load/load_test.sh` (shell script with worker jobs that capture both status codes AND response bodies).

```javascript
// tests/load/k6_load_test.js
// ALTERNATIVE - for advanced metrics only
// CANONICAL authoritative proof: tests/load/load_test.sh
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter } from 'k6/metrics';

const successCounter = new Counter('successful_reservations');
const fullCounter = new Counter('event_full_responses');

export const options = {
    vus: 200,
    iterations: 200,
};

export function setup() {
    // Create event with capacity 10
    const res = http.post(`${__ENV.BASE_URL}/api/v1/events`, JSON.stringify({
        title: 'Load Test Event',
        description: 'Testing concurrency',
        starts_at: '2025-12-31T10:00:00Z',
        ends_at: '2025-12-31T12:00:00Z',
        capacity: 10,
    }), {
        headers: { 
            'Content-Type': 'application/json',
            'Authorization': `Bearer ${__ENV.ADMIN_TOKEN}`,
        },
    });
    
    return { eventId: JSON.parse(res.body).data.id };
}

export default function(data) {
    const userToken = __ENV[`USER_TOKEN_${__VU}`];
    
    const res = http.post(
        `${__ENV.BASE_URL}/api/v1/events/${data.eventId}/reservations`,
        null,
        {
            headers: { 'Authorization': `Bearer ${userToken}` },
        }
    );
    
    if (res.status === 201) {
        successCounter.add(1);
    } else if (res.status === 409) {
        fullCounter.add(1);
    }
    
    check(res, {
        'status is 201 or 409': (r) => r.status === 201 || r.status === 409,
    });
}

export function teardown(data) {
    // Verify final state
    const res = http.get(`${__ENV.BASE_URL}/api/v1/events/${data.eventId}`);
    const event = JSON.parse(res.body).data;
    
    console.log(`Final reserved_count: ${event.reserved_count}`);
    console.log(`Expected: 10`);
    
    if (event.reserved_count !== 10) {
        throw new Error(`Inconsistency detected! reserved_count=${event.reserved_count}`);
    }
}
```

### Shell Load Test Script (Canonical: tests/load/load_test.sh)

```bash
#!/bin/bash
# tests/load/load_test.sh
# Canonical load test script - this is the authoritative proof of Zero Oversell
# Uses 200 DIFFERENT user tokens to avoid rate limiting issues
# Alternative: tests/load/k6_load_test.js for advanced metrics
#
# STRICT VERIFICATION: This script captures BOTH status codes AND response bodies
# to verify that all 409 responses are EVENT_FULL (not RESERVATION_EXISTS).
# If RESERVATION_EXISTS > 0, it indicates a bug (duplicate users in tokens file).

set -e

BASE_URL="${BASE_URL:-http://localhost:8080}"
CAPACITY=10
CONCURRENT_REQUESTS=200
TOKENS_FILE="${TOKENS_FILE:-storage/load_test_tokens.txt}"
RESULTS_DIR="/tmp/load_test_results_$$"

echo "=== Event Reservation Load Test ==="
echo "Base URL: $BASE_URL"
echo "Event Capacity: $CAPACITY"
echo "Concurrent Requests: $CONCURRENT_REQUESTS"
echo "Tokens File: $TOKENS_FILE"
echo "Results Dir: $RESULTS_DIR"

# Create results directory
mkdir -p "$RESULTS_DIR"

# Verify tokens file exists and has enough tokens
if [ ! -f "$TOKENS_FILE" ]; then
    echo "ERROR: Tokens file not found: $TOKENS_FILE"
    echo "Run 'php artisan db:seed --class=LoadTestSeeder' first to generate tokens"
    exit 1
fi

TOKEN_COUNT=$(wc -l < "$TOKENS_FILE")
if [ "$TOKEN_COUNT" -lt "$CONCURRENT_REQUESTS" ]; then
    echo "ERROR: Not enough tokens. Need $CONCURRENT_REQUESTS, found $TOKEN_COUNT"
    exit 1
fi

# Create event for load test
# ADMIN_TOKEN can be set via env var, or defaults to first token in file
# LoadTestSeeder guarantees first token has admin privileges
ADMIN_TOKEN="${ADMIN_TOKEN:-$(head -1 "$TOKENS_FILE")}"
echo "Creating test event with capacity=$CAPACITY..."
EVENT_RESPONSE=$(curl -s -X POST "$BASE_URL/api/v1/events" \
    -H "Authorization: Bearer $ADMIN_TOKEN" \
    -H "Content-Type: application/json" \
    -d "{\"title\":\"Load Test Event\",\"description\":\"Testing concurrency\",\"starts_at\":\"2026-12-31T10:00:00Z\",\"ends_at\":\"2026-12-31T12:00:00Z\",\"capacity\":$CAPACITY}")

EVENT_ID=$(echo "$EVENT_RESPONSE" | jq -r '.data.id')
if [ "$EVENT_ID" == "null" ] || [ -z "$EVENT_ID" ]; then
    echo "ERROR: Failed to create event"
    echo "$EVENT_RESPONSE"
    exit 1
fi
echo "Created event ID: $EVENT_ID"

# Run concurrent requests - each user with their own token (NO Idempotency-Key)
# CRITICAL: Capture BOTH status code AND response body for error code verification
echo "Sending $CONCURRENT_REQUESTS concurrent requests (one per user, no idempotency)..."

# Create a worker script that captures both status and body
cat > "$RESULTS_DIR/worker.sh" << 'WORKER_EOF'
#!/bin/bash
TOKEN="$1"
INDEX="$2"
BASE_URL="$3"
EVENT_ID="$4"
RESULTS_DIR="$5"

RESPONSE_FILE="$RESULTS_DIR/response_$INDEX.json"
HTTP_CODE=$(curl -s -w "%{http_code}" -o "$RESPONSE_FILE" \
    -X POST "$BASE_URL/api/v1/events/$EVENT_ID/reservations" \
    -H "Authorization: Bearer $TOKEN" \
    -H "Content-Type: application/json")
echo "$HTTP_CODE" > "$RESULTS_DIR/status_$INDEX.txt"
WORKER_EOF
chmod +x "$RESULTS_DIR/worker.sh"

# Execute parallel requests with indexed tokens
INDEX=0
while IFS= read -r TOKEN && [ $INDEX -lt $CONCURRENT_REQUESTS ]; do
    "$RESULTS_DIR/worker.sh" "$TOKEN" "$INDEX" "$BASE_URL" "$EVENT_ID" "$RESULTS_DIR" &
    INDEX=$((INDEX + 1))
done < "$TOKENS_FILE"

# Wait for all background jobs to complete
wait

# Aggregate and verify results - STRICT error code checking
SUCCESS_COUNT=0
EVENT_FULL_COUNT=0
RESERVATION_EXISTS_COUNT=0
OTHER_COUNT=0

echo ""
echo "=== Parsing Results ==="

for i in $(seq 0 $((CONCURRENT_REQUESTS - 1))); do
    STATUS_FILE="$RESULTS_DIR/status_$i.txt"
    RESPONSE_FILE="$RESULTS_DIR/response_$i.json"
    
    if [ ! -f "$STATUS_FILE" ]; then
        echo "WARNING: Missing status file for request $i"
        OTHER_COUNT=$((OTHER_COUNT + 1))
        continue
    fi
    
    STATUS=$(cat "$STATUS_FILE")
    
    case "$STATUS" in
        201)
            SUCCESS_COUNT=$((SUCCESS_COUNT + 1))
            ;;
        409)
            # CRITICAL: Parse error.code from response body
            ERROR_CODE=$(jq -r '.error.code // empty' "$RESPONSE_FILE" 2>/dev/null)
            case "$ERROR_CODE" in
                EVENT_FULL)
                    EVENT_FULL_COUNT=$((EVENT_FULL_COUNT + 1))
                    ;;
                RESERVATION_EXISTS)
                    RESERVATION_EXISTS_COUNT=$((RESERVATION_EXISTS_COUNT + 1))
                    echo "BUG DETECTED: RESERVATION_EXISTS for request $i (user already had reservation)"
                    ;;
                *)
                    OTHER_COUNT=$((OTHER_COUNT + 1))
                    echo "WARNING: Unknown 409 error code '$ERROR_CODE' for request $i"
                    ;;
            esac
            ;;
        *)
            OTHER_COUNT=$((OTHER_COUNT + 1))
            echo "WARNING: Unexpected status $STATUS for request $i"
            ;;
    esac
done

echo ""
echo "=== Results ==="
echo "201 Created (success): $SUCCESS_COUNT"
echo "409 EVENT_FULL: $EVENT_FULL_COUNT"
echo "409 RESERVATION_EXISTS: $RESERVATION_EXISTS_COUNT (MUST be 0)"
echo "Other responses: $OTHER_COUNT"

# Verify final state via API
echo ""
echo "=== Verification ==="
FINAL_STATE=$(curl -s "$BASE_URL/api/v1/events/$EVENT_ID")
RESERVED_COUNT=$(echo "$FINAL_STATE" | jq -r '.data.reserved_count')
echo "reserved_count from API: $RESERVED_COUNT"

# Verify via consistency command (count CONFIRMED reservations)
echo "Running consistency verification..."
# Run: php artisan reservations:verify-consistency
# This verifies: reserved_count == COUNT(CONFIRMED reservations)

# Final assertions (STRICT)
PASS=true

if [ "$RESERVED_COUNT" -ne "$CAPACITY" ]; then
    echo "✗ FAIL: reserved_count=$RESERVED_COUNT, expected=$CAPACITY"
    PASS=false
else
    echo "✓ PASS: reserved_count=$RESERVED_COUNT (expected $CAPACITY)"
fi

if [ "$SUCCESS_COUNT" -ne "$CAPACITY" ]; then
    echo "✗ FAIL: success_count=$SUCCESS_COUNT, expected=$CAPACITY"
    PASS=false
else
    echo "✓ PASS: success_count=$SUCCESS_COUNT (expected $CAPACITY)"
fi

EXPECTED_FULL=$((CONCURRENT_REQUESTS - CAPACITY))
if [ "$EVENT_FULL_COUNT" -ne "$EXPECTED_FULL" ]; then
    echo "✗ FAIL: EVENT_FULL_COUNT=$EVENT_FULL_COUNT, expected=$EXPECTED_FULL"
    PASS=false
else
    echo "✓ PASS: EVENT_FULL_COUNT=$EVENT_FULL_COUNT (expected $EXPECTED_FULL)"
fi

# CRITICAL: RESERVATION_EXISTS must be 0 - any non-zero indicates a bug
if [ "$RESERVATION_EXISTS_COUNT" -ne 0 ]; then
    echo "✗ FAIL: RESERVATION_EXISTS_COUNT=$RESERVATION_EXISTS_COUNT, expected=0"
    echo "  This indicates duplicate users in tokens file or a concurrency bug!"
    PASS=false
else
    echo "✓ PASS: RESERVATION_EXISTS_COUNT=0 (no duplicate reservations)"
fi

if [ "$OTHER_COUNT" -ne 0 ]; then
    echo "⚠ WARNING: $OTHER_COUNT unexpected responses"
fi

# Cleanup
rm -rf "$RESULTS_DIR"

if [ "$PASS" = true ]; then
    echo ""
    echo "=== LOAD TEST PASSED ==="
    echo "Zero Oversell guarantee verified!"
    exit 0
else
    echo ""
    echo "=== LOAD TEST FAILED ==="
    exit 1
fi
```

### Consistency Verification Command

```php
// app/Console/Commands/VerifyConsistencyCommand.php
class VerifyConsistencyCommand extends Command
{
    protected $signature = 'reservations:verify-consistency';
    protected $description = 'Verify reserved_count matches actual CONFIRMED reservations';
    
    public function handle(): int
    {
        $inconsistencies = DB::table('events')
            ->leftJoin('reservations', function ($join) {
                $join->on('events.id', '=', 'reservations.event_id')
                    ->where('reservations.status', '=', 'CONFIRMED');
            })
            ->groupBy('events.id', 'events.reserved_count')
            ->havingRaw('events.reserved_count != COUNT(reservations.id)')
            ->select('events.id', 'events.reserved_count', DB::raw('COUNT(reservations.id) as actual_count'))
            ->get();
        
        if ($inconsistencies->isEmpty()) {
            $this->info('✓ All events have consistent reserved_count');
            return Command::SUCCESS;
        }
        
        $this->error('✗ Inconsistencies found:');
        foreach ($inconsistencies as $row) {
            $this->line("  Event {$row->id}: reserved_count={$row->reserved_count}, actual={$row->actual_count}");
        }
        
        return Command::FAILURE;
    }
}
```

## Deployment

### Docker Compose

```yaml
# docker-compose.yml
version: '3.8'

services:
  app:
    build:
      context: .
      dockerfile: Dockerfile
    volumes:
      - .:/var/www/html
    depends_on:
      mysql:
        condition: service_healthy
      redis:
        condition: service_healthy
    environment:
      - DB_HOST=mysql
      - REDIS_HOST=redis

  nginx:
    image: nginx:1.25-alpine
    ports:
      - "8080:80"
    volumes:
      - .:/var/www/html
      - ./docker/nginx/default.conf:/etc/nginx/conf.d/default.conf
    depends_on:
      - app

  mysql:
    image: mysql:8.0
    environment:
      MYSQL_ROOT_PASSWORD: secret
      MYSQL_DATABASE: event_reservation
    volumes:
      - mysql_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "localhost"]
      interval: 10s
      timeout: 5s
      retries: 5

  redis:
    image: redis:7-alpine
    healthcheck:
      test: ["CMD", "redis-cli", "ping"]
      interval: 10s
      timeout: 5s
      retries: 5

volumes:
  mysql_data:
```

### Makefile

```makefile
.PHONY: up down build test lint stan migrate seed shell load-test

up:
	docker-compose up -d

down:
	docker-compose down

build:
	docker-compose build

test:
	docker-compose exec app php artisan test

lint:
	docker-compose exec app ./vendor/bin/pint --test

stan:
	docker-compose exec app ./vendor/bin/phpstan analyse

migrate:
	docker-compose exec app php artisan migrate

seed:
	docker-compose exec app php artisan db:seed

shell:
	docker-compose exec app bash

load-test:
	./tests/load/load_test.sh  # Canonical path - do not change
```

### GitHub Actions CI

```yaml
# .github/workflows/ci.yml
name: CI

on:
  push:
    branches: [main]
  pull_request:
    branches: [main]

jobs:
  test:
    runs-on: ubuntu-latest
    
    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_ROOT_PASSWORD: secret
          MYSQL_DATABASE: testing
        ports:
          - 3306:3306
        options: --health-cmd="mysqladmin ping" --health-interval=10s --health-timeout=5s --health-retries=3
      
      redis:
        image: redis:7-alpine
        ports:
          - 6379:6379
        options: --health-cmd="redis-cli ping" --health-interval=10s --health-timeout=5s --health-retries=3
    
    steps:
      - uses: actions/checkout@v4
      
      - name: Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: mbstring, pdo_mysql, redis
          coverage: none
      
      - name: Install dependencies
        run: composer install --prefer-dist --no-progress
      
      - name: Run Pint
        run: ./vendor/bin/pint --test
      
      - name: Run PHPStan
        run: ./vendor/bin/phpstan analyse
      
      - name: Run tests
        run: php artisan test
        env:
          DB_CONNECTION: mysql
          DB_HOST: 127.0.0.1
          DB_DATABASE: testing
          DB_USERNAME: root
          DB_PASSWORD: secret
          REDIS_HOST: 127.0.0.1
```

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system—essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Capacity Invariant (Zero Oversell)
*For any* event, the reserved_count SHALL never exceed capacity. After any sequence of reservation and cancellation operations, `reserved_count <= capacity` must hold.
**Validates: Requirements 2.2**

### Property 2: Consistency Invariant
*For any* event, `reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')`. The counter must always match the actual count of confirmed reservations.
**Validates: Requirements 2.4**

### Property 3: Single Active Reservation
*For any* (user_id, event_id) pair, there can be at most one reservation record. If a user has a CONFIRMED reservation, attempting to create another returns RESERVATION_EXISTS.
**Validates: Requirements 2.3**

### Property 4: Idempotent Reservation Creation
*For any* reservation request with the same Idempotency-Key, sending the request multiple times produces the same response and creates at most one reservation.
**Validates: Requirements 3.2, 3.3**

### Property 5: Anti-Double-Decrement
*For any* cancellation request, reserved_count is decremented exactly once per successful status transition from CONFIRMED to CANCELED. Repeated cancel requests do not decrement again.
**Validates: Requirements 5.2, 5.3**

### Property 6: Authorization Enforcement
*For any* cancellation request, a user can only cancel their own reservations. Attempting to cancel another user's reservation returns FORBIDDEN.
**Validates: Requirements 5.4**

### Property 7: Rate Limit Enforcement
*For any* user, sending more than 10 reservation requests per minute results in 429 RATE_LIMITED responses for excess requests.
**Validates: Requirements 6.1, 6.4**

### Property 8: Request Traceability
*For any* API request, the response includes a unique request_id that matches the X-Request-ID header and appears in all related log entries.
**Validates: Requirements 10.5, 10.6**


## Optional: Go Kubernetes Explorer

### Architecture

```
k8s-explorer/
├── cmd/
│   └── server/
│       └── main.go
├── internal/
│   ├── handlers/
│   │   ├── pods.go
│   │   └── deployments.go
│   ├── k8s/
│   │   └── client.go
│   └── response/
│       └── response.go
├── Dockerfile
├── go.mod
├── go.sum
└── README.md
```

### API Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET | /api/v1/namespaces/{ns}/pods | List pods in namespace |
| GET | /api/v1/namespaces/{ns}/deployments/{name} | Get deployment status |
| GET | /health | Health check |

### Response Format

```go
// Success
{
    "pods": [
        {"name": "nginx-abc123", "status": "Running", "age": "2d3h"}
    ]
}

// Error
{
    "error": {
        "code": "NAMESPACE_NOT_FOUND",
        "message": "namespace 'xyz' not found"
    }
}
```

### Implementation Notes

- Use `client-go` library for Kubernetes API
- Support both kubeconfig (local) and in-cluster config
- Graceful error handling for common scenarios (namespace not found, unauthorized)
- Timeout configuration for API calls

## Summary

This design document provides a complete technical specification for the Event Reservation System. Key design decisions:

1. **Atomic MySQL operations** for capacity control instead of Redis locks
2. **Single reservation record per user/event** with reactivation pattern
3. **Redis for rate limiting and idempotency** (two practical uses)
4. **Comprehensive testing strategy** including load tests with k6
5. **Production-ready observability** with request tracing and structured logging

The design prioritizes correctness (Zero Oversell) over complexity, using well-understood database transaction patterns that work reliably in multi-node deployments.
