# Changelog

All notable changes to this project will be documented in this file.

## [v1.0-locked] - 2026-01-07

### 🎯 Release Highlights

This is the final, locked release for submission. All specs, docs, and tests are frozen.

### ✅ Core Features

- **Zero Oversell Guarantee**: Atomic MySQL transactions ensure `reserved_count ≤ capacity` always
- **Idempotency Support**: `Idempotency-Key` header for duplicate-safe reservations (24h TTL)
- **Rate Limiting**: Redis-backed per-user limits (10/min for mutations, 60/min for reads)
- **Consistency Verification**: `php artisan reservations:verify-consistency` command

### 🧪 Testing & Proof

- **150 unit/feature tests** passing
- **Concurrency HTTP tests** with TRUE parallel requests (Guzzle Pool)
- **N=200 authoritative proof**: 10 success, 190 EVENT_FULL, 0 RESERVATION_EXISTS
- **Anti-double-decrement** verified for cancel operations

### 📚 Documentation

- **OpenAPI 3.0** specification with examples for all endpoints
- **ARCHITECTURE.md** with traceability table linking invariants to test methods
- **SUBMISSION.md** for 60-second judge grading
- **Version stamp** `v1.0 (locked)` in all docs

### 🔒 Security

- Server-generated `request_id` (never accept from client)
- `X-Correlation-ID` validation and sanitization
- Sensitive data redaction policy (Authorization, tokens, passwords)
- `AUTH_ENABLED` production guard (fail-to-boot if misconfigured)

### 🛠 DevOps

- Docker Compose with healthchecks (MySQL, Redis)
- Makefile with `demo`, `test-concurrency`, `test-concurrency-full` targets
- GitHub Actions CI workflow
- `scripts/judge/quick_verify.sh` for one-command verification

### 📋 Out of Scope (Documented)

- Role-based access control (RBAC)
- Event status lifecycle (only PUBLISHED)
- Per-IP rate limiting
- Payment integration
- Go Kubernetes Explorer (optional bonus)

---

## Canonical Files

| Type | Path |
|------|------|
| Requirements | `.kiro/specs/event-reservation-system/requirements.md` |
| Design | `.kiro/specs/event-reservation-system/design.md` |
| Tasks | `.kiro/specs/event-reservation-system/tasks.md` |
| OpenAPI | `docs/openapi.yaml` |
| Architecture | `docs/ARCHITECTURE.md` |
