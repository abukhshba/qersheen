# قرشين (Qershen) — Backend API

Laravel 13 · MySQL · Sanctum tokens · `/api/v1` · `Africa/Cairo` · EGP (amounts in piasters).

## Requirements
- PHP 8.3+ with `pdo_mysql`, `mbstring`, `bcmath`, `intl` (recommended)
- Composer 2
- MySQL 8.0+ (or MariaDB 10.6+)

## Local setup

```bash
cd backend
composer install
cp .env.example .env          # skip if .env exists
php artisan key:generate
```

Create the database (utf8mb4 is required for Arabic):

```sql
CREATE DATABASE qershen CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'qershen'@'localhost' IDENTIFIED BY 'change-me';
GRANT ALL PRIVILEGES ON qershen.* TO 'qershen'@'localhost';
```

Set `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` in `.env`, then:

```bash
php artisan migrate --seed     # system categories + the owner profile and its imported history (QERSHEN_OWNER_* in .env)
php artisan serve --host=0.0.0.0 --port=8000
```

Owner login: the email or phone set in `QERSHEN_OWNER_EMAIL` / `QERSHEN_OWNER_PHONE`, with your own password. Email and phone are unique per user (normalised: case, `+20`, Arabic digits).

Tests use in-memory SQLite and need no MySQL: `php artisan test`.

## Key design decisions
| Topic | Approach |
|---|---|
| Money | Integer piasters everywhere (`*_minor` bigint). `amount_minor` is always positive; `type` gives the sign. |
| Balances | `accounts.balance_minor = opening_balance_minor + Σ transactions`, recomputed on each write (observer / end of sync), so it can't drift. Editing a balance back-solves the opening balance. |
| Timezone | `APP_TIMEZONE=Africa/Cairo`. The MySQL session `time_zone` is set to Cairo's *current* offset at runtime, which handles DST and needs no MySQL tz tables (shared hosts rarely load them). Month boundaries use the user's timezone. |
| Envelope | Every response is `{ success, message, data }`; errors add `error_code` and `errors`. Messages are Arabic. |
| Trial | Registration creates a `trial` subscription ending in `QERSHEN_TRIAL_DAYS` (30) and a default "كاش" account. Lapsed plans flip to `expired` lazily and via the hourly `subscriptions:expire`. |
| Freemium | Core tracking (accounts, categories, transactions, budgets, dashboard) is always free. `EnsureProOrTrial` gates `/ai/*` only, returning `403` + `error_code: subscription_required`. |
| AI | `AiProvider` interface → `MockAiProvider` (Egyptian-Arabic keyword rules + templated insights). Results are cached (summary per ISO week, suggestions per text), rate-limited (`AI_RATE_LIMIT_PER_HOUR`), and logged to `ai_usage_logs`. `WarmWeeklySummary` job + weekly schedule pre-generate summaries. Providers only ever receive aggregates. |
| Offline sync | `POST /transactions/sync` with `client_uuid` idempotency, last-write-wins on `updated_at` (ties go to the server, so replays are no-ops), soft deletes via `deleted_at`, per-item rejection, and a `server_changes` delta since `last_synced_at`. |

### Adding a real AI provider
1. Create `app/Services/Ai/YourProvider.php` implementing `AiProvider` (map its token usage into `AiResult::$tokensUsed`).
2. Add a `match` arm in `AppServiceProvider::register()`, e.g. `'yourvendor' => $app->make(YourProvider::class)`.
3. Set `AI_DRIVER=yourvendor` plus the vendor's key in `.env`.

## API reference (`/api/v1`)
All authenticated routes need `Authorization: Bearer <token>` and `Accept: application/json`.

| Method | Path | Notes |
|---|---|---|
| POST | `/auth/register` | name, email, phone?, password, password_confirmation → `{ token, user, subscription }` |
| POST | `/auth/login` | `login` (email **or** Egyptian mobile), password |
| POST | `/auth/logout` | revokes the current token |
| GET | `/auth/me` | user + subscription status |
| GET | `/dashboard/summary?month=YYYY-MM` | income, expenses, net, savings_rate, top_categories, recent_transactions, total_balance |
| GET | `/subscription` | plan, status, trial_days_remaining / 30, has_pro_access |
| CRUD | `/accounts` | `balance_minor` on create = opening balance; on update = corrected current balance |
| CRUD | `/categories` | `?type=` `?q=`; system categories are read-only (403) |
| CRUD | `/transactions` | filters: `month`, `from`, `to`, `type`, `category_id`, `account_id`, `q`, `per_page` (≤100). POST is idempotent on `client_uuid` |
| POST | `/transactions/sync` | `{ last_synced_at?, changes: [{ client_uuid, account_id, category_id, type, amount_minor, notes, occurred_at, updated_at, deleted_at? }] }` (≤500) → `{ applied, skipped, rejected, server_changes, accounts, server_time }` |
| CRUD | `/budgets` | `?month=` (default: current); `category_id: null` = overall budget; responses include `spent_minor`, `remaining_minor`, `progress`, `is_over` |
| GET | `/ai/weekly-summary` | Pro/trial; `?refresh=1` to regenerate |
| POST | `/ai/suggest-category` | Pro/trial; `{ text, type? }` |

Paginated lists return `data: { items: [...], meta: { current_page, last_page, per_page, total } }`.

## Production deployment

### VPS (recommended)
```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=CategorySeeder --force
php artisan config:cache && php artisan route:cache && php artisan event:cache
```
- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, a real `APP_URL`, `CACHE_STORE=redis` (or `database`), `QUEUE_CONNECTION=redis` (or `database`).
- Cron: `* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1`
- Queue worker (supervisor/systemd): `php artisan queue:work --tries=2 --max-time=3600`
- Serve over HTTPS only. Tokens are bearer credentials.

### Shared hosting / cPanel / Hostinger
1. **PHP version**: in hPanel/cPanel "Select PHP Version" pick 8.3+ and enable `pdo_mysql`, `mbstring`, `bcmath`, `intl`, `fileinfo`.
2. **Upload**: put the project *outside* `public_html` (e.g. `~/qershen`), then either
   - point the (sub)domain's document root at `~/qershen/public` (Hostinger: Websites → Advanced → change root; cPanel: Domains), **or**
   - if the root can't be changed, copy the contents of `public/` into `public_html/` and edit `public_html/index.php` paths to `__DIR__.'/../qershen/vendor/autoload.php'` and `__DIR__.'/../qershen/bootstrap/app.php'`.
3. **Dependencies**: run `composer install --no-dev -o` over SSH (Hostinger Premium+ has SSH and Composer). Without SSH, run it locally and upload `vendor/`.
4. **Database**: create the DB/user in the panel (Hostinger prefixes names, e.g. `u123456_qershen`), use `DB_HOST=localhost`, and collation `utf8mb4_unicode_ci`.
5. **Migrate**: `php artisan migrate --force && php artisan db:seed --class=CategorySeeder --force`. With no SSH, use a one-off protected route or the panel's terminal.
6. **Permissions**: `storage/` and `bootstrap/cache/` must be writable (755/775).
7. **Cron**: in the panel's Cron Jobs, run every minute:
   `/usr/bin/php /home/USER/qershen/artisan schedule:run >/dev/null 2>&1` (Hostinger shows the exact PHP path).
8. **Queues without a daemon**: set `QUEUE_CONNECTION=database` and add a second cron:
   `/usr/bin/php /home/USER/qershen/artisan queue:work --stop-when-empty --max-time=50 >/dev/null 2>&1`,
   or use `QUEUE_CONNECTION=sync` (AI calls then run inline, which is fine with the mock provider).
9. **Cache**: `CACHE_STORE=database` or `file` (Redis is rarely available on shared plans).
10. **Timezone**: no MySQL tz tables are needed. The app sets the session offset itself.
11. Enable the free SSL in the panel and force HTTPS.
