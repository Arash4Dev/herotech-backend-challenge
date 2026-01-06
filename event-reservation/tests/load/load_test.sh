#!/bin/bash

# =============================================================================
# Event Reservation System - Load Test Script (CANONICAL)
# =============================================================================
#
# This is the CANONICAL authoritative proof of Zero Oversell.
#
# Scenario:
# - 200 unique users send concurrent requests to reserve an event with capacity 10
# - Expected: exactly 10 succeed (201), exactly 190 get EVENT_FULL (409)
# - No RESERVATION_EXISTS (each user is unique)
#
# Usage:
#   ./tests/load/load_test.sh [BASE_URL]
#
# Prerequisites:
#   - jq installed
#   - curl installed
#   - LoadTestSeeder run: php artisan db:seed --class=LoadTestSeeder
#   - Tokens file: storage/load_test_tokens.txt
#
# @see Requirements 11.4
# =============================================================================

set -e

# Configuration
BASE_URL="${1:-http://localhost:8000}"
TOKENS_FILE="storage/load_test_tokens.txt"
RESULTS_DIR="storage/load_test_results"
CAPACITY=10
EXPECTED_SUCCESS=10
EXPECTED_EVENT_FULL=190
EXPECTED_RESERVATION_EXISTS=0

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

echo "=============================================="
echo "Event Reservation System - Load Test"
echo "=============================================="
echo "Base URL: $BASE_URL"
echo "Tokens file: $TOKENS_FILE"
echo ""

# Check prerequisites
if ! command -v jq &> /dev/null; then
    echo -e "${RED}ERROR: jq is required but not installed.${NC}"
    exit 1
fi

if ! command -v curl &> /dev/null; then
    echo -e "${RED}ERROR: curl is required but not installed.${NC}"
    exit 1
fi

if [ ! -f "$TOKENS_FILE" ]; then
    echo -e "${RED}ERROR: Tokens file not found: $TOKENS_FILE${NC}"
    echo "Run: php artisan db:seed --class=LoadTestSeeder"
    exit 1
fi

# Count tokens
TOKEN_COUNT=$(wc -l < "$TOKENS_FILE" | tr -d ' ')
echo "Found $TOKEN_COUNT tokens"

if [ "$TOKEN_COUNT" -lt 200 ]; then
    echo -e "${RED}ERROR: Need at least 200 tokens, found $TOKEN_COUNT${NC}"
    exit 1
fi

# Setup results directory
rm -rf "$RESULTS_DIR"
mkdir -p "$RESULTS_DIR"

# Create event with capacity 10
echo ""
echo "Creating event with capacity $CAPACITY..."
FIRST_TOKEN=$(head -n 1 "$TOKENS_FILE")

EVENT_RESPONSE=$(curl -s -X POST "$BASE_URL/api/v1/events" \
    -H "Authorization: Bearer $FIRST_TOKEN" \
    -H "Content-Type: application/json" \
    -H "Accept: application/json" \
    -d "{
        \"title\": \"Load Test Event\",
        \"description\": \"Event for load testing\",
        \"starts_at\": \"$(date -u -d '+1 day' '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || date -u -v+1d '+%Y-%m-%dT%H:%M:%SZ')\",
        \"ends_at\": \"$(date -u -d '+2 days' '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || date -u -v+2d '+%Y-%m-%dT%H:%M:%SZ')\",
        \"capacity\": $CAPACITY
    }")

EVENT_ID=$(echo "$EVENT_RESPONSE" | jq -r '.data.id')

if [ "$EVENT_ID" == "null" ] || [ -z "$EVENT_ID" ]; then
    echo -e "${RED}ERROR: Failed to create event${NC}"
    echo "$EVENT_RESPONSE"
    exit 1
fi

echo "Created event ID: $EVENT_ID"

# Worker function
worker() {
    local token="$1"
    local event_id="$2"
    local result_file="$3"
    
    # Make request and capture both status and body
    response=$(curl -s -w "\n%{http_code}" -X POST "$BASE_URL/api/v1/events/$event_id/reservations" \
        -H "Authorization: Bearer $token" \
        -H "Content-Type: application/json" \
        -H "Accept: application/json")
    
    # Split response and status code
    http_code=$(echo "$response" | tail -n 1)
    body=$(echo "$response" | sed '$d')
    
    # Extract error code if present
    error_code=$(echo "$body" | jq -r '.error.code // empty')
    
    # Write result
    echo "$http_code|$error_code" > "$result_file"
}

export -f worker
export BASE_URL

# Execute 200 concurrent requests
echo ""
echo "Sending 200 concurrent requests..."
echo "This may take a moment..."

# Read tokens and launch workers
i=0
while IFS= read -r token && [ $i -lt 200 ]; do
    worker "$token" "$EVENT_ID" "$RESULTS_DIR/result_$i.txt" &
    ((i++))
done < "$TOKENS_FILE"

# Wait for all workers to complete
wait

echo "All requests completed."

# Count results
echo ""
echo "Analyzing results..."

SUCCESS_COUNT=0
EVENT_FULL_COUNT=0
RESERVATION_EXISTS_COUNT=0
OTHER_COUNT=0

for result_file in "$RESULTS_DIR"/result_*.txt; do
    if [ -f "$result_file" ]; then
        result=$(cat "$result_file")
        http_code=$(echo "$result" | cut -d'|' -f1)
        error_code=$(echo "$result" | cut -d'|' -f2)
        
        if [ "$http_code" == "201" ]; then
            ((SUCCESS_COUNT++))
        elif [ "$http_code" == "409" ]; then
            if [ "$error_code" == "EVENT_FULL" ]; then
                ((EVENT_FULL_COUNT++))
            elif [ "$error_code" == "RESERVATION_EXISTS" ]; then
                ((RESERVATION_EXISTS_COUNT++))
            else
                ((OTHER_COUNT++))
            fi
        else
            ((OTHER_COUNT++))
        fi
    fi
done

# Print results
echo ""
echo "=============================================="
echo "RESULTS"
echo "=============================================="
echo "201 Created:           $SUCCESS_COUNT (expected: $EXPECTED_SUCCESS)"
echo "409 EVENT_FULL:        $EVENT_FULL_COUNT (expected: $EXPECTED_EVENT_FULL)"
echo "409 RESERVATION_EXISTS: $RESERVATION_EXISTS_COUNT (expected: $EXPECTED_RESERVATION_EXISTS)"
echo "Other:                 $OTHER_COUNT (expected: 0)"
echo ""

# Verify database state
echo "Verifying database state..."
RESERVED_COUNT=$(curl -s "$BASE_URL/api/v1/events/$EVENT_ID" \
    -H "Accept: application/json" | jq -r '.data.reserved_count')

echo "reserved_count: $RESERVED_COUNT (expected: $EXPECTED_SUCCESS)"

# Run consistency check
echo ""
echo "Running consistency check..."
php artisan reservations:verify-consistency
CONSISTENCY_EXIT=$?

# Final assertions
echo ""
echo "=============================================="
echo "ASSERTIONS"
echo "=============================================="

PASS=true

if [ "$SUCCESS_COUNT" -ne "$EXPECTED_SUCCESS" ]; then
    echo -e "${RED}FAIL: Expected $EXPECTED_SUCCESS successes, got $SUCCESS_COUNT${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: Exactly $EXPECTED_SUCCESS requests succeeded${NC}"
fi

if [ "$EVENT_FULL_COUNT" -ne "$EXPECTED_EVENT_FULL" ]; then
    echo -e "${RED}FAIL: Expected $EXPECTED_EVENT_FULL EVENT_FULL, got $EVENT_FULL_COUNT${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: Exactly $EXPECTED_EVENT_FULL requests got EVENT_FULL${NC}"
fi

if [ "$RESERVATION_EXISTS_COUNT" -ne "$EXPECTED_RESERVATION_EXISTS" ]; then
    echo -e "${RED}FAIL: Expected $EXPECTED_RESERVATION_EXISTS RESERVATION_EXISTS, got $RESERVATION_EXISTS_COUNT${NC}"
    echo -e "${RED}This indicates a bug - each user should be unique!${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: No RESERVATION_EXISTS (each user is unique)${NC}"
fi

if [ "$OTHER_COUNT" -ne 0 ]; then
    echo -e "${RED}FAIL: Got $OTHER_COUNT unexpected responses${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: No unexpected responses${NC}"
fi

if [ "$RESERVED_COUNT" -ne "$EXPECTED_SUCCESS" ]; then
    echo -e "${RED}FAIL: reserved_count is $RESERVED_COUNT, expected $EXPECTED_SUCCESS${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: reserved_count is correct${NC}"
fi

if [ "$CONSISTENCY_EXIT" -ne 0 ]; then
    echo -e "${RED}FAIL: Consistency check failed${NC}"
    PASS=false
else
    echo -e "${GREEN}PASS: Consistency check passed${NC}"
fi

# Cleanup
rm -rf "$RESULTS_DIR"

echo ""
echo "=============================================="
if [ "$PASS" = true ]; then
    echo -e "${GREEN}LOAD TEST PASSED - Zero Oversell Verified!${NC}"
    exit 0
else
    echo -e "${RED}LOAD TEST FAILED${NC}"
    exit 1
fi
