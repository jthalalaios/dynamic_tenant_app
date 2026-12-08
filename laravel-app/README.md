# laravel-app: the Workspace API

Laravel 13 / PHP 8.6 token API (Passport) behind the clinic and shop frontends, with Reverb for
real-time chat. Setup, features, API overview and deployment are documented in the
[project README](../README.md); Kubernetes in [deploy/k8s](../deploy/k8s/README.md).

## Where things live

| Path | What |
|---|---|
| `config/permissions.php` | Every permission and the system roles per theme (synced on boot) |
| `config/tenancy.php` | Themes, the workspace per theme, registration role, pagination bounds |
| `app/Services/Marketplace` | Orders (`OrderService`), the customer cart and checkout (`CartService`) |
| `app/Services/Chat` | Rooms, live (unstored) messages, Announcements history, moderation |
| `app/Http/Controllers/Api/V1` | Controllers per area: `Shop` (public catalogue), `Marketplace`, `Doctor`, `Chat`, `Admin`, `Auth`, `Payments` |
| `app/Http/Resources` | Every JSON shape the API returns (paginated collections carry `meta` / `links`) |
| `database/migrations` | Schema, data migrations and `CONCURRENTLY` built indexes (PostgreSQL) |
| `tests/Feature` | Pest suite (in-memory SQLite) |

## Commands (from the repository root)

```bash
docker compose exec laravel-app php artisan test                          # 250 tests
docker compose exec -u www-data laravel-app php artisan app:deploy      # migrate + permissions:sync (runs on every boot)
docker compose exec laravel-app vendor/bin/pint                          # code style
```

Run the tests as the container's default user, as above: their throwaway Passport keys live in a
directory only that user can read. They never touch the stack's database or its log file.
