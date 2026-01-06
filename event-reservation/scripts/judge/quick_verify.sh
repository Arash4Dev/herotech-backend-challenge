#!/bin/bash
# quick_verify.sh - One-command verification for judges
# Usage: ./scripts/judge/quick_verify.sh [--full]
#
# --full: Run N=200 concurrency test (authoritative proof)

set -e

FULL_MODE=false
if [ "$1" = "--full" ]; then
    FULL_MODE=true
fi

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║     Event Reservation System - Quick Verification            ║"
echo "║     Spec/Docs Version: v1.0 (locked)                        ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""

PASS_COUNT=0
FAIL_COUNT=0

run_step() {
    local step_name="$1"
    local command="$2"
    
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "▶ $step_name"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    
    if eval "$command"; then
        echo "✓ PASS: $step_name"
        PASS_COUNT=$((PASS_COUNT + 1))
    else
        echo "✗ FAIL: $step_name"
        FAIL_COUNT=$((FAIL_COUNT + 1))
    fi
    echo ""
}

# Step 1: make demo (lint + stan + tests + consistency)
run_step "make demo (full verification)" "make demo"

# Step 2: Concurrency test N=50
run_step "Concurrency test (N=50)" "make test-concurrency"

# Step 3: Full concurrency test N=200 (if --full flag)
if [ "$FULL_MODE" = true ]; then
    run_step "Concurrency test (N=200 - authoritative)" "CONCURRENCY_TEST_USERS=200 make test-concurrency-full"
fi

# Step 4: Consistency verification
run_step "Consistency verification" "make verify"

# Final Summary
echo "╔══════════════════════════════════════════════════════════════╗"
echo "║                    VERIFICATION SUMMARY                      ║"
echo "╠══════════════════════════════════════════════════════════════╣"
echo "║  Passed: $PASS_COUNT                                                    ║"
echo "║  Failed: $FAIL_COUNT                                                    ║"
echo "╚══════════════════════════════════════════════════════════════╝"

if [ "$FAIL_COUNT" -eq 0 ]; then
    echo ""
    echo "🎉 ALL CHECKS PASSED - Zero Oversell Guarantee Verified!"
    echo ""
    exit 0
else
    echo ""
    echo "❌ SOME CHECKS FAILED - Please review above output"
    echo ""
    exit 1
fi
