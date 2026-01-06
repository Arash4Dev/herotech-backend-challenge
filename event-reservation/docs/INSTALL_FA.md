# راهنمای نصب و اجرا

> **نسخه مستندات: v1.0 (قفل شده)**

---

## آدرس پیش‌فرض API

| محیط | Base URL | توضیح |
|------|----------|-------|
| Docker | `http://localhost` | پورت 80 (nginx) |
| Native | `http://localhost:8080` | پورت 8080 (artisan serve) |

> **نکته:** در تمام مثال‌های این سند، از `http://localhost:8080` استفاده شده. اگر از Docker استفاده می‌کنید، پورت را حذف کنید.

---

## پیش‌نیازها

### با Docker (پیشنهادی)

| ابزار | نسخه | توضیح |
|-------|------|-------|
| Docker Desktop | 4.x+ | شامل Docker Compose |
| Git | 2.x+ | برای clone پروژه |
| Make | - | معمولاً در Linux/Mac موجود است |

> **نکته:** در برخی سیستم‌ها دستور `docker compose` (بدون خط تیره) است. اگر `docker-compose` کار نکرد، از `docker compose` استفاده کنید.

### بدون Docker

| ابزار | نسخه | توضیح |
|-------|------|-------|
| PHP | 8.2+ | با extensionهای: pdo_mysql, redis, mbstring |
| Composer | 2.x | مدیریت پکیج‌های PHP |
| MySQL | 8.0+ | دیتابیس اصلی |
| Redis | 7.x | برای rate limiting و idempotency |
| Git | 2.x+ | برای clone پروژه |

### برای Load Test

| ابزار | نصب | توضیح |
|-------|-----|-------|
| bash | - | پوسته اجرای اسکریپت |
| jq | `brew install jq` / `apt install jq` | پارس JSON |
| curl | - | ارسال درخواست HTTP |

> **Windows:** پیشنهاد می‌شود load test را داخل WSL2 اجرا کنید.

### سیستم‌عامل‌های تست‌شده

- ✅ Windows 10/11 (با Docker Desktop + WSL2)
- ✅ macOS (با Docker Desktop)
- ✅ Ubuntu 22.04+ (با Docker یا native)

---

## نصب و اجرا با Docker (مسیر پیشنهادی)

### قدم ۱: Clone و تنظیم اولیه

```bash
git clone <repository-url>
cd event-reservation

# کپی فایل تنظیمات
cp .env.example .env
```

### قدم ۲: راه‌اندازی سرویس‌ها

```bash
# بالا آوردن containerها
make up

# نصب dependencies و setup اولیه
make install
```

### قدم ۳: اجرای migrations و seed

```bash
make fresh
```

### قدم ۴: بررسی سلامت سرویس

```bash
# Docker (پورت 80)
curl http://localhost/api/v1/health

# Native (پورت 8080)
curl http://localhost:8080/api/v1/health
```

خروجی مورد انتظار:
```json
{
  "success": true,
  "data": {
    "status": "healthy",
    "services": {"mysql": "up", "redis": "up"}
  }
}
```

### یک دستور برای همه چیز

```bash
# اول سرویس‌ها را بالا بیاورید
make up

# سپس verification کامل
make demo
```

**`make demo` چه کار می‌کند:**
- ✅ `migrate:fresh --seed` - بازسازی دیتابیس
- ✅ `pint --test` - بررسی code style
- ✅ `phpstan analyse` - static analysis
- ✅ `php artisan test` - اجرای تست‌ها
- ✅ `verify-consistency` - بررسی یکپارچگی داده

---

## نصب و اجرا بدون Docker

### قدم ۱: نصب dependencies

```bash
composer install
cp .env.example .env
php artisan key:generate
```

### قدم ۲: تنظیم دیتابیس

در فایل `.env`:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=event_reservation
DB_USERNAME=root
DB_PASSWORD=your_password
```

ایجاد دیتابیس:
```sql
CREATE DATABASE event_reservation CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### قدم ۳: تنظیم Redis

در فایل `.env`:
```env
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null
```

### قدم ۴: اجرای migrations

```bash
php artisan migrate --seed
```

### قدم ۵: راه‌اندازی سرور

```bash
php artisan serve --port=8080
```

---

## اجرای تست‌ها

### تست‌های اصلی (Unit/Feature)

```bash
# با Docker
make test

# بدون Docker
php artisan test --exclude-group=concurrency-http
```

**نتیجه مورد انتظار:** ~150 تست پاس

### بررسی کیفیت کد

```bash
# Lint check
make lint

# Static analysis
make stan

# Consistency verification
make verify
```

### تست‌های همزمانی (Concurrency)

```bash
# N=50 کاربر (پیش‌فرض CI)
make test-concurrency

# N=200 کاربر (اثبات قطعی Zero Oversell)
CONCURRENCY_TEST_USERS=200 make test-concurrency-full
```

### Load Test

```bash
# اجرای load test script
./tests/load/load_test.sh
```

**فایل توکن‌ها:** `storage/load_test_tokens.txt`

### یک دستور برای داور

```bash
./scripts/judge/quick_verify.sh --full
```

---

## انتظارات داور از خروجی‌ها

### تست همزمانی N=200

| متریک | مقدار مورد انتظار |
|--------|-------------------|
| 201 Created | **دقیقاً 10** |
| 409 EVENT_FULL | **دقیقاً 190** |
| 409 RESERVATION_EXISTS | **دقیقاً 0** |
| reserved_count | **10** |
| COUNT(CONFIRMED) | **10** |

### Consistency Verification

```bash
php artisan reservations:verify-consistency
```

خروجی مورد انتظار:
```
Starting consistency verification...
✓ All N events are consistent.
```

---

## عیب‌یابی (Troubleshooting)

### ❌ Redis بالا نیست

**علامت:** Health endpoint برمی‌گرداند 503 با `redis: down`

**راه حل:**
```bash
# بررسی وضعیت container
docker-compose ps        # یا: docker compose ps

# restart کردن Redis
docker-compose restart redis   # یا: docker compose restart redis
```

### ❌ MySQL Port Conflict

**علامت:** خطای `port 3306 already in use`

**راه حل:**
```bash
# پیدا کردن پروسه
netstat -ano | findstr :3306  # Windows
lsof -i :3306                  # Linux/Mac

# یا تغییر port در docker-compose.yml
```

### ❌ Permission Error روی storage (Linux/Mac)

**علامت:** خطای `Permission denied` برای logs یا cache

**راه حل:**
```bash
chmod -R 775 storage bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
```

### ❌ فایل .env ناقص

**علامت:** خطاهای config یا database connection

**راه حل:**
```bash
cp .env.example .env
php artisan key:generate
php artisan config:clear
```

### ❌ Docker کند است

**راه حل‌ها:**
- افزایش RAM اختصاص‌یافته به Docker Desktop (حداقل 4GB)
- استفاده از WSL2 در Windows
- غیرفعال کردن file sharing برای فولدرهای غیرضروری

### ❌ Windows: مشکلات خاص

**Make ندارید:**
- از WSL2 استفاده کنید (پیشنهادی)
- یا Git Bash نصب کنید
- یا دستورات را مستقیم اجرا کنید (بدون make)

**Load/Concurrency test کار نمی‌کند:**
- حتماً از WSL2 استفاده کنید
- `jq` را نصب کنید: `sudo apt install jq`

**docker-compose شناخته نمی‌شود:**
- از `docker compose` (بدون خط تیره) استفاده کنید

---

## نکات مهم داوری

### Out of Scope (خارج از محدوده)

| قابلیت | وضعیت |
|--------|-------|
| Role-based access control (RBAC) | خارج از محدوده - هر کاربر auth شده می‌تواند event بسازد |
| Event lifecycle پیچیده | ساده است (PUBLISHED/CANCELED)، گردش‌کار Draft/Scheduling خارج از محدوده |
| Per-IP rate limiting | فقط per-user پیاده‌سازی شده |
| Payment integration | خارج از محدوده |

### SQLite vs MySQL

| نوع تست | دیتابیس | دلیل |
|---------|---------|------|
| Unit/Feature | SQLite | سرعت بالا (~40 ثانیه) |
| Concurrency | MySQL | تست واقعی InnoDB locking |

### AUTH_ENABLED Guard

در production، اگر `AUTH_ENABLED=false` باشد، اپلیکیشن **fail-to-boot** می‌کند:

```php
if (app()->environment('production') && !config('auth.enabled')) {
    throw new RuntimeException('AUTH_ENABLED must be true in production');
}
```

---

## لینک‌های مرتبط

| سند | مسیر |
|-----|------|
| README | [README.md](../README.md) |
| راهنمای تحویل | [SUBMISSION.md](../SUBMISSION.md) |
| OpenAPI Spec | [docs/openapi.yaml](openapi.yaml) |
| معماری | [docs/ARCHITECTURE.md](ARCHITECTURE.md) |
| امنیت | [SECURITY.md](../SECURITY.md) |
| تغییرات | [CHANGELOG.md](../CHANGELOG.md) |

---

## دستورات Makefile

```bash
make help                    # نمایش همه دستورات
make up                      # راه‌اندازی Docker
make down                    # توقف Docker
make install                 # نصب اولیه
make test                    # تست‌های unit/feature
make test-concurrency        # تست همزمانی N=50
make test-concurrency-full   # تست همزمانی N=200
make lint                    # بررسی code style
make stan                    # static analysis
make verify                  # consistency check
make demo                    # اجرای کامل verification
make fresh                   # migrate:fresh + seed
make shell                   # shell داخل container
```
