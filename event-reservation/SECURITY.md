# Security Policy

> **Spec/Docs Version: v1.0 (locked)**

## Security Controls

### Authentication

- **Laravel Sanctum** with Bearer token authentication
- Required for: event creation, reservations, cancellation
- Public endpoints: health check, event listing, event details

### Request Tracing

- **Server-generated `request_id`** (UUID v4) for every request
- Never accept `request_id` from client headers (security hardening)
- `X-Correlation-ID` accepted but validated:
  - Max 128 characters
  - Control characters stripped
  - Stored separately from `request_id`

### Idempotency

- `Idempotency-Key` header for reservation endpoint only
- Key validation: 1-256 chars, alphanumeric + dash/underscore
- 24-hour TTL in Redis
- Prevents duplicate reservations on network retry

### Rate Limiting

- **Per-user** rate limits via Redis
- Mutation endpoints: 10 requests/minute
- Read endpoints: 60 requests/minute
- Returns `429 RATE_LIMITED` with `Retry-After` header

### Data Redaction Policy

The following are **NEVER logged**:

| Field/Pattern | Location |
|---------------|----------|
| `Authorization` header | Request headers |
| `Cookie` header | Request headers |
| `X-API-Key` header | Request headers |
| `*token*` fields | Request/Response body |
| `*password*` fields | Request body |
| `*secret*` fields | Config/Env |

### Production Guards

```php
// AUTH_ENABLED must be true in production
if (app()->environment('production') && !config('auth.enabled')) {
    throw new RuntimeException('AUTH_ENABLED must be true in production');
}
```

## Out of Scope

| Feature | Status |
|---------|--------|
| Role-based access control (RBAC) | Out of scope |
| Per-IP rate limiting | Out of scope |
| Admin role for event creation | Out of scope |
| OAuth/OIDC integration | Out of scope |

## Reporting Security Issues

If you discover a security vulnerability, please report it to:

- Email: security@example.com (placeholder)
- Do NOT open a public GitHub issue for security vulnerabilities

We will acknowledge receipt within 48 hours and provide a detailed response within 7 days.

## Threat Model Summary

| Threat | Mitigation |
|--------|------------|
| Oversell (race condition) | Atomic MySQL UPDATE with capacity check |
| Duplicate reservations | Unique constraint + idempotency |
| Rate abuse | Per-user Redis rate limiting |
| Request spoofing | Server-generated request_id |
| Token leakage | Redaction policy in logs |
| Auth bypass in prod | Fail-to-boot guard |
