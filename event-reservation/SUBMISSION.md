# Submission Guide

> **Spec/Docs Version: v1.0 (locked)**

## 🎯 Release Notes (v1.0-locked)

- ✅ **Zero Oversell Proof**: N=200 concurrent users → exactly 10 success, 190 EVENT_FULL, 0 RESERVATION_EXISTS
- ✅ **Idempotency Correctness**: Same `Idempotency-Key` returns cached response, creates only 1 reservation
- ✅ **Rate Limit Correctness**: 11th request in 1 minute returns 429 RATE_LIMITED
- ✅ **Observability**: Unique `request_id` per request, sensitive data redaction, audit logging

---

## How to Grade in 60 Seconds

```bash
# Option 1: One-command verification
./scripts/judge/quick_verify.sh --full

# Option 2: Manual steps
make up && make demo
CONCURRENCY_TEST_USERS=200 make test-concurrency-full
docker compose exec app php artisan reservations:verify-consistency
```

## What to Run (Detailed)

```bash
# 1. Start services and full verification
make up && make demo

# 2. Zero Oversell proof (authoritative, N=200)
CONCURRENCY_TEST_USERS=200 make test-concurrency-full

# 3. Consistency verification
docker compose exec app php artisan reservations:verify-consistency
```

---

## ✅ Final Gate Results (Verified)

```
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
▶ Pint (Code Style)
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
PASS - 78 files checked

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
▶ PHPStan (Static Analysis)
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
[OK] No errors

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
▶ PHPUnit (Tests)
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
Tests:    150 passed (641 assertions)
Duration: ~29s

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
▶ Consistency Verification
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
✓ All events are consistent.

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
▶ Sanity Check (deprecated patterns)
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
xargs -P: 0 matches
hey -n: 0 matches
HIGHLY RECOMMENDED: 0 matches
```

---

## Expected Outputs

### `make demo`

```
[1/5] Running migrations (fresh)
[2/5] Running lint check (Pint)
[3/5] Running static analysis (PHPStan)
[4/5] Running unit/feature tests
[5/5] Running consistency verification

Tests:    150 passed
✓ All events are consistent.
```

### `make test-concurrency-full` (N=200)

| Metric | Expected Value |
|--------|----------------|
| 201 Created | 10 |
| 409 EVENT_FULL | 190 |
| 409 RESERVATION_EXISTS | 0 |
| reserved_count | 10 |
| COUNT(CONFIRMED) | 10 |

### `php artisan reservations:verify-consistency`

```
Starting consistency verification...
✓ All N events are consistent.
```

## Known Tradeoffs

| Decision | Tradeoff | Rationale |
|----------|----------|-----------|
| SQLite for unit tests | Some MySQL constraints enforced via service layer | Fast test execution (~40s) |
| MySQL for concurrency tests | Slower but accurate | Tests real InnoDB locking behavior |
| Per-user rate limiting only | No per-IP protection | Simplicity, out of scope |
| Lifecycle ساده (PUBLISHED/CANCELED) | بدون DRAFT/ARCHIVED و مدیریت چرخه‌عمر پیشرفته | محدودیت دامنه چالش |

## Out of Scope

| Feature | Notes |
|---------|-------|
| Role-based access control (RBAC) | Any authenticated user can create events |
| Event status lifecycle | Only PUBLISHED status used |
| Per-IP rate limiting | Only per-user implemented |
| Payment integration | Not in requirements |
| Event search/filtering | Basic listing only |
| Admin dashboard | API only |
| Go Kubernetes Explorer | Optional bonus (Task 23) |

## Correctness Properties (Invariants)

| # | Invariant | Evidence |
|---|-----------|----------|
| 1 | `reserved_count ≤ capacity` | `ConcurrencyHttpTest::test_n_parallel_requests_exactly_capacity_succeed` |
| 2 | `reserved_count == COUNT(CONFIRMED)` | `VerifyConsistencyCommand` |
| 3 | One CONFIRMED per user/event | `ConcurrencyHttpTest::test_same_user_double_fire` |
| 4 | Idempotency works | `ConcurrencyHttpTest::test_idempotency_with_concurrent_requests` |
| 5 | Cancel decrements once | `ConcurrencyHttpTest::test_double_cancel_concurrent` |

## Canonical Files

| Type | Path |
|------|------|
| Requirements | `.kiro/specs/event-reservation-system/requirements.md` |
| Design | `.kiro/specs/event-reservation-system/design.md` |
| Tasks | `.kiro/specs/event-reservation-system/tasks.md` |
| OpenAPI | `docs/openapi.yaml` |
| Architecture | `docs/ARCHITECTURE.md` |


## Judge Scripts

| Script | Purpose |
|--------|---------|
| `scripts/judge/quick_verify.sh` | One-command full verification |
| `scripts/judge/quick_verify.sh --full` | Include N=200 authoritative test |
| `scripts/judge/smoke_api.sh` | Quick API curl examples |
| `scripts/judge/print_versions.sh` | Display all component versions |
