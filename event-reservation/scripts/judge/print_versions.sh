#!/bin/bash
# print_versions.sh - Display all component versions
# Usage: ./scripts/judge/print_versions.sh

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║           Event Reservation System - Versions                ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""

echo "Spec/Docs Version: v1.0 (locked)"
echo ""

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ Application Stack"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

# PHP Version
echo -n "PHP:      "
docker-compose exec -T app php -v 2>/dev/null | head -1 || echo "N/A"

# Laravel Version
echo -n "Laravel:  "
docker-compose exec -T app php artisan --version 2>/dev/null || echo "N/A"

# MySQL Version
echo -n "MySQL:    "
docker-compose exec -T mysql mysql --version 2>/dev/null || echo "N/A"

# Redis Version
echo -n "Redis:    "
docker-compose exec -T redis redis-server --version 2>/dev/null || echo "N/A"

# Nginx Version
echo -n "Nginx:    "
docker-compose exec -T nginx nginx -v 2>&1 || echo "N/A"

echo ""
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ Docker Containers"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
docker-compose ps 2>/dev/null || echo "Docker not running"

echo ""
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "▶ Dev Tools"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo -n "Pint:     "
docker-compose exec -T app ./vendor/bin/pint --version 2>/dev/null || echo "N/A"

echo -n "PHPStan:  "
docker-compose exec -T app ./vendor/bin/phpstan --version 2>/dev/null || echo "N/A"

echo -n "PHPUnit:  "
docker-compose exec -T app ./vendor/bin/phpunit --version 2>/dev/null || echo "N/A"

echo ""
