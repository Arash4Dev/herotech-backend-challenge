#!/bin/bash
# smoke_api.sh - Quick API smoke test with curl examples
# Usage: ./scripts/judge/smoke_api.sh

set -e

BASE_URL="${BASE_URL:-http://localhost}"

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║           Event Reservation API - Smoke Test                 ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""
echo "Base URL: $BASE_URL"
echo ""

# Health Check
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ GET /api/v1/health"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
curl -s -X GET "$BASE_URL/api/v1/health" \
    -H "Accept: application/json" | jq .
echo ""

# List Events
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ GET /api/v1/events"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
curl -s -X GET "$BASE_URL/api/v1/events?page=1&per_page=5" \
    -H "Accept: application/json" | jq .
echo ""

# Get Event Details (ID=1)
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ GET /api/v1/events/1"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
curl -s -X GET "$BASE_URL/api/v1/events/1" \
    -H "Accept: application/json" | jq .
echo ""

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║                    SMOKE TEST COMPLETE                       ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""
echo "Note: For authenticated endpoints, set AUTH_TOKEN environment variable"
echo "Example: AUTH_TOKEN=your_token ./scripts/judge/smoke_api.sh"
