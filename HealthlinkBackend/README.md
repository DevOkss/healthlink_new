# HealthLink Backend

Laravel API for **HealthLink**, the unified community health information system for BHWs, RHMs, and PHNs in Tangub City.

- **Live API:** https://healthlink.devokss.online
- **Health check:** https://healthlink.devokss.online/up
- **Deployment runbook:** [DEPLOYMENT.md](DEPLOYMENT.md)

## What it does

- **Submission workflow:** BHW → BHW Head → RHM → PHN. Only PHN-received records become official.
- **Records:** households, families, members, family planning, deworming, and Vitamin A.
- **Scoped access:** BHW/BHW Head see assigned barangays, RHM/RHM Head see their cluster, PHN and admin are city-wide. Search and filters can only narrow that scope.
- **Reports:** Excel/PDF survey, masterlist, WRA, family planning, and service reports. Multi-barangay exports produce one sheet/table per barangay.
- **Officially received data only:** reports and reviewer-facing lists never expose working records that the PHN has not received.
- **Offline support:** bearer-token API consumed by the PWA, with idempotent sync of queued field records.

## Stack

Laravel 12 · PHP 8.3 · MySQL 8 (production) / SQLite (tests) · Sanctum · maatwebsite/excel · dompdf · database queue.

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
# configure DB_* in .env
php artisan migrate --seed
php artisan serve
```

The seeders create the role list, Tangub City clusters/barangays, reference data, and the development `admin` / `password` account.

Run the test suite with:

```bash
php artisan test
```

## Project map

| Path | Purpose |
|---|---|
| `app/Http/Controllers/Api` | API endpoints |
| `app/Services/ScopeService.php` | Role/barangay/cluster scoping |
| `app/Services/ReportScope.php` | Report scoping and filter parsing |
| `app/Services/SurveyReportBuilder.php` | Report datasets shared by Excel and PDF |
| `database/migrations` | Current (consolidated) schema history |
| `tests/Feature` | API, workflow, scoping, and report tests |

The PWA lives in [`../HealthlinkPWA`](../HealthlinkPWA).
