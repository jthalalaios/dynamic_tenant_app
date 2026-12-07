# Workspace: multi-theme clinic & shop platform

One **Laravel 13** API and one **Vue 3** single-page app that serve two branded products from the same codebase:

- **Clinic** (`doctor` theme): patients, appointments, check-in with staff presence, reports.
- **Shop** (`marketplace` theme): products, stock, orders, sales insights.

Both share authentication, role-based access control, team administration, a real-time chat (Laravel Reverb) and branded, bilingual (English / Greek) emails. Everything runs with one `docker compose up`.

---

## Contents

- [Highlights](#highlights)
- [Architecture](#architecture)
- [Getting started](#getting-started)
- [Configuration](#configuration)
- [Features](#features)
  - [Workspaces and sign-up](#workspaces-and-sign-up)
  - [Authentication](#authentication)
  - [Roles and permissions](#roles-and-permissions)
  - [Clinic](#clinic)
  - [Shop](#shop)
  - [Administration](#administration)
  - [Live chat](#live-chat)
  - [Branded emails](#branded-emails)
  - [Themes, languages and time zones](#themes-languages-and-time-zones)
- [API overview](#api-overview)
- [Project structure](#project-structure)
- [Scaling and Kubernetes](#scaling-and-kubernetes)
- [Development](#development)
- [Notes](#notes)

---

## Highlights

- **Two products, one codebase.** The tenant type (`doctor` / `marketplace`) picks the menu, the features, the colours, and the email templates.
- **One workspace per theme.** Everyone who signs up joins *Acme Clinic* or *Acme Market* as a chat-only **Member**; administrators promote them.
- **Fine-grained permissions.** 32 permissions in 10 groups, roles editable from the UI. The API enforces them, and the UI only hides what it can't use.
- **Real-time chat.** Rooms with audiences (everyone, admins only, specific roles), presence, typing indicators, unread badges, and mute and lock moderation.
- **Branded emails.** Verification and password-reset emails are designed per theme, sent as the organization, and written in the recipient's language.
- **Load-balanced Docker stack.** nginx balances the API across PHP-FPM replicas and websockets across Reverb nodes (Redis pub/sub). Migrations run on every boot, once across replicas (a release lock), and every service is health-checked.
- **Built for 100k+ users.** Indexed, column-selective queries; keyset-paginated chat directory; Redis for cache, queue, sessions, rate limits and websocket fan-out; Kubernetes manifests behind a Gateway API load balancer ([deploy/k8s](deploy/k8s/README.md)).
- **Multi-currency and card payments.** EUR base currency, per-user display currency with correct decimals per currency (JPY 0, KWD 3), hourly exchange rates, and a pluggable payment provider (Stripe by default) for orders and visit fees.
- **Tested.** 169 backend feature tests (Pest), strict TypeScript with vue-tsc, including checks for unknown components.

---

## Architecture

```mermaid
flowchart LR
    Browser["Browser<br/>Vue 3 SPA :5173"]
    subgraph Docker
        Vite["vue3-frontend<br/>Vite dev server (Node 24)"]
        Nginx["nginx :8080<br/>load balancer"]
        App["laravel-app × API_REPLICAS<br/>PHP 8.6 FPM"]
        Reverb["reverb × REVERB_REPLICAS<br/>WebSocket servers"]
        Queue["queue<br/>queue:work"]
        Sched["scheduler<br/>schedule:work"]
        PG[("PostgreSQL 19")]
        Redis[("Redis 8.12")]
    end
    Browser -- "HTML / JS" --> Vite
    Browser -- "REST /api/v1 (Bearer token)" --> Nginx
    Browser -- "WebSocket /app/{key}" --> Nginx
    Nginx -- "FastCGI, least_conn" --> App
    Nginx -- "proxy, least_conn" --> Reverb
    App -- "publish events" --> Reverb
    Queue -- "publish events" --> Reverb
    Reverb <-- "pub/sub" --> Redis
    App --> PG
    App --> Redis
    Queue --> Redis
    Sched --> Redis
```

| Layer | Technology |
|---|---|
| API | Laravel 13.45, PHP 8.6 (FPM), Laravel Passport 13 (personal access tokens), Pest 5 |
| Realtime | Laravel Reverb 1.14 (Pusher protocol, `ext-ev` epoll loop), Laravel Echo 2 + pusher-js |
| Frontend | Vue 3.5, TypeScript 6 (strict, vue-tsc), Vite 8, Pinia, Vue Router 5, vue-i18n 11, PrimeVue 4 (Aura) |
| Data | PostgreSQL 19, Redis 8.12 (client: `predis/predis`) |
| Infra | Docker Compose, nginx 1.31 (edge load balancer), Node 24 LTS; Kubernetes with Gateway API / Envoy Gateway ([deploy/k8s](deploy/k8s/README.md)) |

### Docker services

| Service | Role | Host port |
|---|---|---|
| `nginx` | Edge load balancer: the API (FastCGI) across the `laravel-app` replicas, websockets (`/app/*`) across the `reverb` replicas. Both upstreams re-resolve through Docker DNS, so scaling needs no reload | `8080` |
| `laravel-app` | PHP-FPM API, `API_REPLICAS` containers (default 2). On boot each one takes a release lock shared by the replicas and runs the release once: dependencies if missing, Passport keys, migrations, permission sync, seed on first boot. Then FPM starts | via nginx |
| `queue` | Redis queue worker (mail, broadcasts, exchange-rate fetches), recycled hourly | – |
| `scheduler` | `schedule:work`: `presence:close-stale` every 5 minutes, `exchange-rates:fetch` hourly, `passport:purge` daily (all `onOneServer`) | – |
| `reverb` | WebSocket servers (`REVERB_REPLICAS`, default 2), same image as `laravel-app`; Redis pub/sub connects them | via nginx |
| `vue3-frontend` | Vite dev server for the SPA (runs as the unprivileged `node` user) | `5173` |
| `postgres` | PostgreSQL 19 | `127.0.0.1:5438` |
| `redis-alpine` | Redis (password protected, AOF): cache, queue, sessions, rate limits, Reverb pub/sub | `127.0.0.1:6379` |
| `vue3-doctor`, `vue3-market` | Optional standalone single-theme frontends (`--profile standalone`) | `5174`, `5175` |

`laravel-app` only reports *healthy* once the release has succeeded and PHP-FPM is listening; nginx, `queue`, `scheduler` and `reverb` wait for that. Scale at runtime with `docker compose up -d --no-recreate --scale laravel-app=3 --scale reverb=3`.

### Load balancing and websocket scale-out

| Concern | How it works |
|---|---|
| API | nginx `least_conn` across every `laravel-app` replica. Replicas are found through Docker DNS (refreshed every 2s), so scaling needs no nginx reload. |
| Failover | A stopped replica drops packets instead of refusing them, so nginx gives each connect 1s and then retries the request on another replica (`fastcgi_next_upstream` / `proxy_next_upstream`). With an API replica and a Reverb node stopped under load, every request still succeeded. |
| Websockets | Browsers connect to any Reverb node; nginx balances them `least_conn` (9 sockets on 3 nodes → 3/3/3). No sticky sessions needed. |
| Pub/sub | `REVERB_SCALING_ENABLED=true`: each node publishes to Redis what it receives (Laravel broadcasts, whispers, presence joins and leaves) and delivers what the others publish. Presence rosters and the Reverb HTTP API are answered across all nodes. |
| Redis restart | Reverb resubscribes and the queue worker reconnects; nothing needs a restart. |
| Publishing | Laravel publishes to `reverb:8080` (any node) with a 2s connect / 5s request timeout (`REVERB_PUBLISH_*`), so a hung node can't stall API requests; the change is saved either way and clients resync on reconnect. |

---

## Getting started

**Requirements:** Docker with Compose v2.

1. Create the root `.env` (read by `docker-compose.yml`). See [Configuration](#configuration) for the variables.
2. Create `laravel-app/.env` from `laravel-app/.env.example`, and set `APP_KEY` and your SMTP settings.
3. Start everything:

   ```bash
   docker compose up -d --build --wait
   ```

4. Open **http://localhost:5173**.

**Upgrading an existing checkout** (from the PHP 8.5 / PostgreSQL 18 / Node 22 stack):

- PostgreSQL 19 cannot read an 18 data directory and refuses to start on it. Run `configuration/postgres/upgrade-major.sh` once: it stops the stack, dumps the database with the 18 image, checks the dump, restores it into 19 and starts everything again (the dump stays in `backups/`, git-ignored).
- The frontends use new `*-node24-modules` volumes (Node 24, non-root). The old ones can go: `docker volume rm vue3-frontend-node-modules vue3-doctor-node-modules vue3-market-node-modules vue3-frontend-data-logs`.
- Rebuild the images: `docker compose up -d --build --wait`.

On first boot the database is migrated and seeded with demo data. Every demo account's password is `password`:

| Workspace | Email | Roles |
|---|---|---|
| Acme Clinic | `admin@clinic.test` | Administrator + Doctor |
| Acme Clinic | `doctor@clinic.test` | Doctor |
| Acme Clinic | `reception@clinic.test` | Receptionist |
| Acme Market | `admin@market.test` | Administrator |
| Acme Market | `manager@market.test` | Store manager |
| Acme Market | `sales@market.test` | Sales associate |

To also run the standalone clinic and shop frontends:

```bash
docker compose --profile standalone up -d
```

---

## Configuration

### Root `.env` (Docker Compose)

| Variable | Purpose |
|---|---|
| `POSTGRES_DB_CONNECTION`, `POSTGRES_DB_HOST`, `POSTGRES_DB_PORT`, `POSTGRES_DB_HOST_PORT` | Database connection (`pgsql`, `postgres`, `5432`, host port) |
| `POSTGRES_DB_DATABASE`, `POSTGRES_DB_USERNAME`, `POSTGRES_DB_PASSWORD` | Database name and credentials |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_HOST_PORT` | Redis |
| `HTTP_HOST_PORT`, `HTTP_PORT` | nginx (API and websockets) |
| `API_REPLICAS`, `REVERB_REPLICAS` | PHP-FPM and Reverb containers behind nginx (default 2 each) |
| `VITE_API_URL`, `VITE_PORT` | Where the SPA reaches the API (e.g. `http://localhost:8080/api`) |
| `VITE_APP_THEMES`, `VITE_THEME_HOSTS` | Themes offered by the multi-theme SPA; theme per hostname |
| `TENANCY_THEMES` | Themes the backend serves (empty = all) |
| `AUTH_VERIFY_EMAIL` | Require email verification before using the app (`true`) |
| `FRONTEND_URL_DOCTOR`, `FRONTEND_URL_MARKETPLACE` | Only when the standalone frontends run: where emailed links point |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Reverb credentials (the key is public; keep the secret private) |
| `REVERB_PUBLIC_HOST`, `REVERB_PUBLIC_PORT`, `REVERB_PUBLIC_SCHEME` | Where browsers open the websocket (nginx) |
| `REVERB_ALLOWED_ORIGINS` | Browser origins (hosts) allowed to open a socket (`localhost`; never `*` outside local experiments) |

### `laravel-app/.env` (Laravel)

`APP_KEY`, `APP_ENV`, and `MAIL_*` (SMTP). Optional workspace settings:

| Variable | Default |
|---|---|
| `TENANCY_DOCTOR_WORKSPACE` / `_NAME` | `acme-clinic` / `Acme Clinic` |
| `TENANCY_MARKETPLACE_WORKSPACE` / `_NAME` | `acme-market` / `Acme Market` |
| `TENANCY_WORKSPACE_TIMEZONE` | `Europe/Athens` |
| `AUTH_TOKEN_TTL_MINUTES` | `720` |
| `AUTH_VERIFICATION_TTL_MINUTES` | `1440` |
| `PRESENCE_TIMEOUT_MINUTES` | `5` |
| `EXCHANGE_RATE_API_KEY` | – (exchangerate-api.com key; secret, keep it out of git) |
| `EXCHANGE_RATE_STALE_AFTER_HOURS` | `48` (older rates are flagged `stale`, still used) |
| `EXCHANGE_RATE_MAX_AGE_HOURS` | empty (optional hard limit: refuse conversions past it; empty = always use the last known rates) |
| `EXCHANGE_RATE_CACHE_STORE` | default store (Redis in Docker / Kubernetes) |
| `PAYMENT_PROVIDER` | `stripe` (default provider; a workspace can override it in `settings.payments.provider`) |
| `PAYMENT_PROVIDERS_ENABLED` | `stripe` (comma-separated) |
| `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET` | – (payments answer `503 payments_unavailable` until both are set) |

Docker passes the database, Redis (`REDIS_CLIENT=predis`, cache / queue / sessions on Redis), Reverb and theme settings into the containers, and those override `laravel-app/.env`.

---

## Features

### Workspaces and sign-up

- **One workspace per theme.** Each theme has a single workspace, configured by slug: *Acme Clinic* (clinic) and *Acme Market* (shop). If a workspace is missing, it's created on demand together with its system roles.
- **Sign-up** asks for name, email, password and theme. The new user joins that theme's workspace as a **Member** (chat only), and the form says which workspace they're joining. An administrator then promotes them on the Team page.
- **Closed workspaces.** Sign-ups are refused while the workspace is deactivated.
- **Data isolation.** Every model is scoped to its workspace by a global tenant scope, applied before route model binding, so records of another workspace are a 404.

### Authentication

- **Tokens.** Bearer tokens from Laravel Passport personal access tokens (12-hour lifetime by default). The API never redirects.
- **Account endpoints:** login, sign-up, logout, current session (`/auth/me`), and profile (time zone, language).
- **Email verification.** The signed link opens the frontend of the account's theme. Until it's verified, the user can only reach their own session pages. Resending is rate-limited and reports mail outages clearly. The waiting page unlocks by itself once the link is opened in another tab, on another device, or when the tab regains focus.
- **Password reset.** The link is themed per account, and when the request comes from a standalone frontend it only acts on accounts of that theme.
- **Rate limits** on authentication, the API, verification emails and chat messages.

### Roles and permissions

All permissions are defined in `config/permissions.php` and synced to the database on every boot. Administrators implicitly hold every permission available to their theme.

| Group | Permissions |
|---|---|
| Common | `users.*`, `roles.*`, `chat.view`, `chat.mute`, `chat.manage` |
| Clinic | `patients.*`, `appointments.*` (including `appointments.check-in` and `appointments.pay`), `presence.toggle`, `reports.view` |
| Shop | `products.*`, `orders.view/create/update/pay`, `marketing.view` |

System roles created for every workspace:

| Clinic | Shop | Access |
|---|---|---|
| Administrator | Administrator | Everything, including team and roles |
| Doctor | Store manager | Day-to-day work, plus `chat.mute` |
| Receptionist | Sales associate | Front-line work, chat |
| Member | Member | Chat only (self-registered users) |

Administrators can create custom roles from a permission matrix. System roles can't be deleted or have their admin flag changed. The last active administrator can't be removed or demoted. Permissions are cached per user and invalidated per workspace the moment roles change.

### Clinic

- **Dashboard:** today's numbers (scheduled, waiting, checked in, staff online) and the live visitor queue.
- **Patients:** search, create, edit and soft-delete.
- **Appointments:** booking, rescheduling and a status workflow (scheduled → checked in → in progress → completed, or cancelled / no-show), with the allowed transitions computed by the API.
- **Check-in** requires the staff member to be **online**. Guests on the public page must sign in before checking in; they're sent back to the appointments page afterwards.
- **Visit fees:** an optional fee and currency per appointment, collected by card. The fee is locked once paid or while a payment is pending.
- **Presence:** an online/offline (on-duty) switch with a heartbeat; stale sessions are closed by the scheduler every 5 minutes, and a "who's online" team view.
- **Reports:** appointment totals by status and by reason over a chosen period, plus fees collected (in EUR).

### Shop

- **Dashboard:** products, active products, units in stock, low-stock items, today's orders, pending orders and revenue, plus recent orders and a low-stock list.
- **Products:** catalogue with SKU, category, price, currency, stock and active flag. Prices are entered with the currency's own decimals.
- **Guests** can browse the shop page, but adding to the cart requires signing in first.
- **Orders:** placing an order checks stock and bills in the chosen currency (products in other currencies are converted at the current rate, and the EUR total and rate are kept on the order); orders can be paid by card; the status workflow is pending → paid → shipped → delivered, or cancelled. Actions are colour-coded pill buttons, and cancelling asks for confirmation.
- **Insights:** best-selling products by units and revenue.

### Administration

Shared by both themes:

- **Team:** invite and edit members (new members get a verification email), assign roles and deactivate members.
- **Roles and permissions:** create and edit roles with a grouped permission matrix.

### Live chat

Real-time team chat, built on Laravel Reverb and Laravel Echo.

**Rooms**

| Room | Who can enter |
|---|---|
| **Global** (default) | Everyone in the workspace. It can't be deleted, and its audience can't be changed. |
| Announcements | Everyone reads; only administrators can post (locked room) |
| Admins | Administrators only |
| Doctors / Store managers | That role, plus administrators |
| Custom rooms | Everyone, admins only, or specific roles |

- **Room management.** Users with `chat.manage` create and edit rooms. Administrators can set any audience; other room managers can only open rooms to everyone or to roles they hold.
- **Access is enforced everywhere.** A room outside your audience is a 404 in the room list, the message history, the members list and by message ID. Its websocket channels refuse you too, so its messages never reach you.

**Messaging**

- Live delivery, typing indicators, and an online list per room through presence channels.
- Unread badges per room, and a total on the navigation link.
- History loads as you scroll up, messages are grouped by author and day, and there's a "new messages" jump button.
- Drafts are kept per room. Enter sends; Shift+Enter starts a new line.
- If the websocket drops, the page catches up after reconnecting and refreshes every 10 seconds in the meantime.

**Moderation**

- Administrators can mute **everyone**, other administrators included.
- Members holding `chat.mute` can mute **everyone except administrators**.
- Nobody can mute themselves.
- Mutes apply to one room or to all rooms, for 15 minutes, 1 hour, 24 hours, 7 days, or until lifted, with an optional reason. Muted members can still read.
- Administrators can **lock** a room, which mutes everyone except administrators.
- The same hierarchy decides who can delete someone else's message.

**Realtime channels**

| Channel | Carries |
|---|---|
| `private-chat.feed.{room}` | A room's messages (only its audience can join) |
| `presence-chat.room.{room}` | Who has the room open, and typing whispers |
| `private-chat.tenant.{id}` | Workspace signals (room changes, mutes) |

### Branded emails

- **Templates per theme.** Each theme has its own email verification and password reset templates (`resources/views/mail/{theme}/`), with a generic fallback for future themes.
- **Branding.** Each theme has its own colours and mark, set in `config/branding.php`. The organization's name is used as the sender name and in the content, and there's a plain-text version of every email.
- **Language.** Emails are written in the recipient's language: theirs, otherwise the workspace's (`lang/{en,el}/mail.php`).
- **Preview without sending** (local only): `http://localhost:8080/dev/mail/{verify-email|reset-password}/{doctor|marketplace}?lang=el&format=text`

### Currencies, exchange rates and payments

- **Base currency: EUR.** Reports, dashboards and revenue are totalled in EUR. Every amount is an integer in the currency's minor unit; `config/currency.php` lists the supported currencies and their decimals (JPY/KRW 0, KWD/BHD 3, the rest 2). Conversions use exact decimal math (brick/math) and round once.
- **Per-user currency.** Users pick a display currency at sign-up, in Settings or in the navbar; amounts in other currencies show an "≈" estimate. Workspaces, users, products, orders and appointments each carry a currency.
- **Exchange rates.** `FetchExchangeRates` runs hourly (`exchange-rates:fetch`, or `--queue`) against exchangerate-api.com, stored against EUR in `exchange_rates` and cached in Redis. A failed fetch is retried after 1 minute, 1 hour, 2 hours, then daily (7 tries), and a retry stops early if another run already refreshed the rates. **A failed fetch never touches the stored rates:** conversions keep using the last known rates, read from Redis (2-hour TTL), then the `exchange_rates` table, then a last-known copy in Redis when the database can't be read; a Redis outage just falls through to the database. Rates older than 48 hours are flagged `stale` and logged, not dropped; conversions only fail (`503 exchange_rate_unavailable`) when no rate was ever fetched, or past `EXCHANGE_RATE_MAX_AGE_HOURS` if you set one. Deploys fetch rates once if none exist.
- **Payments.** `PaymentManager` picks the provider per workspace; Stripe Checkout is the default driver, and others can be added with `PaymentManager::extend()`. Checkout converts the amount, keeps the rate, reuses an open checkout with the same terms and is idempotent. Webhooks are signature-checked, applied once (`payment_webhook_events`), and a second successful capture for the same order or visit is flagged `needs_refund`. Cancelling an order or appointment expires its open checkouts.
- **Local Stripe testing:** put test keys in `laravel-app/.env`, then `stripe listen --forward-to localhost:8080/api/v1/payments/webhooks/stripe` and use the printed `whsec_…` as `STRIPE_WEBHOOK_SECRET`.

### Themes, languages and time zones

- **Multi-theme app.** Guests choose a theme; signing in locks it to the account's workspace type.
- **Standalone apps.** Set `VITE_APP_THEME` or `VITE_THEME_HOSTS`. Each request then sends `X-App-Theme`, so sign-in and password reset only act on accounts of that theme.
- **Per-theme look.** Each theme has its own palette (clinic blue, shop red and amber) and a favicon recoloured to match.
- **Languages.** English and Greek throughout, in both the UI and the API messages.
- **Time zones.** Each user's own, otherwise the browser's or the workspace's. The API stores UTC and returns ISO-8601 dates in the viewer's time zone.

---

## API overview

The API is versioned under `/api/v1`. Responses are JSON, and errors carry a machine-readable `code` where it's useful (e.g. `chat_muted`, `email_unverified`).

| Prefix | Endpoints |
|---|---|
| `GET /app` | Public bootstrap: served themes, workspace names, languages, features, currencies |
| `GET /exchange-rates` | Public: latest EUR-based rates for the supported currencies, with a `stale` flag |
| `/payments` | `{payment}` (status), `POST webhooks/{provider}` (provider-signed, no token) |
| `/auth` | `login`, `register`, `forgot-password`, `reset-password`, `email/verify/{id}/{hash}`, `me`, `logout`, `profile`, `email/resend` |
| `/admin` | `users`, `roles` (REST), `permissions` |
| `/doctor` | `dashboard`, `patients`, `appointments` (+ `check-in`, `status`, `payments`), `presence` (+ `online`, `heartbeat`, `offline`, `team`), `reports/summary` |
| `/marketplace` | `dashboard`, `products`, `orders` (+ `status`, `payments`), `insights/top-products` |
| `/chat` | `rooms` (+ `read`, `messages`), `messages/{id}`, `members`, `mutes` |
| `POST /broadcasting/auth` | Websocket channel authorization (same token and workspace checks) |

---

## Project structure

```
.
├── docker-compose.yml       # development stack (load balanced, see above)
├── configuration/
│   ├── app_conf/          # PHP 8.6 dev image (Dockerfile, entrypoint.sh: locked release, then FPM)
│   ├── fronted_conf/      # Node 24 dev image for the SPA
│   ├── nginx/             # edge load balancer: API upstream + websocket upstream
│   └── postgres/          # upgrade-major.sh (PostgreSQL major upgrades of the compose volume)
├── deploy/
│   ├── docker/            # production images (PHP 8.6 Alpine app, static SPA on nginx)
│   └── k8s/               # Kustomize: base, components, overlays (local kind, production)
├── laravel-app/
│   ├── app/
│   │   ├── Authorization/       # roles, permission registry, cache, sync
│   │   ├── Tenancy/             # tenant scope/context, themes, workspaces
│   │   ├── Services/            # Auth, Admin, Doctor, Marketplace, Chat
│   │   ├── Mail/Branding/       # per-theme email brand + copy
│   │   ├── Notifications/Auth/  # branded verify / reset emails
│   │   ├── Events/Chat/         # broadcast events
│   │   └── Http/                # controllers, requests, resources, middleware
│   ├── config/            # permissions.php, tenancy.php, branding.php, reverb.php
│   ├── database/          # migrations, factories, seeders (demo data)
│   ├── lang/{en,el}/      # API + email wording
│   ├── resources/views/mail/
│   ├── routes/            # api.php, channels.php, web.php, console.php
│   └── tests/Feature/     # Pest test suite
└── vue3-frontend/src/
    ├── api/               # typed HTTP client + endpoints
    ├── stores/            # auth, user, access, preferences, theme, presence, chat
    ├── services/          # theme, realtime (Echo)
    ├── themes/doctor|marketplace/   # theme-specific pages
    ├── views/             # auth, admin, chat, settings, errors
    ├── components/        # shared + chat components
    ├── config/            # navigation, editions (multi / standalone)
    └── locales/           # en.json, el.json
```

---

## Scaling and Kubernetes

The app is sized for workspaces with 100,000+ members. Measured on the compose stack with 100k seeded users (50k per workspace):

| Query | Plan | Time |
|---|---|---|
| Team list, page 1 (`/admin/users`) | index scan `users_tenant_name_id_index` | 0.14 ms |
| Team list, page 3,300 of 3,334 | same index, offset 49,485 | 25 ms |
| Team list total (`COUNT(*)`) | index-only scan | 9 ms |
| Search name / email `ILIKE '%…%'` | trigram GIN indexes (`pg_trgm`) | 10 ms |
| Chat directory page, any depth (`/chat/members`) | keyset (cursor) on the same index | 0.4–0.6 ms (was 122 ms) |

- **Queries** read only the columns the resources render, ordered by `(name, id)` so pages never overlap when names repeat.
- **Pagination**: offset pages with totals for the team table, cursor pages (`meta.next_cursor`, no `COUNT`) for the chat member directory, which loads as you scroll and searches on the server. Online members come from the presence channel.
- **Redis** holds every piece of shared state, so any number of API and Reverb processes can run side by side.
- **Seed test users**: `docker compose exec laravel-app php artisan users:bulk-seed 100000` (idempotent: reruns top up to N; refuses production without `--force`). Every seeded member's password is `password`.

**Kubernetes**: production images (`deploy/docker/`) and Kustomize manifests (`deploy/k8s/`) run the API, Reverb, workers, scheduler and SPA as separate, autoscaled, hardened workloads behind a Gateway API load balancer (Envoy Gateway), with Redis pub/sub between Reverb pods. See **[deploy/k8s/README.md](deploy/k8s/README.md)**; `deploy/k8s/scripts/kind-up.sh` brings it all up on a local kind cluster.

## Development

```bash
# Backend tests (in-memory SQLite, never touches the real database): 169 tests
docker compose exec -u www-data laravel-app php artisan test

# Dependency audits
docker compose exec -u 1000:1000 -e COMPOSER_HOME=/tmp/composer laravel-app composer audit
docker compose exec vue3-frontend npm audit

# Frontend type-check and production build
docker compose exec vue3-frontend npx vue-tsc --noEmit
docker compose exec vue3-frontend npm run build

# Migrations (also run automatically on every start, once across the API replicas)
docker compose exec -u www-data laravel-app php artisan migrate

# Re-sync permissions (also on every start); --roles resets system roles to config
docker compose exec -u www-data laravel-app php artisan permissions:sync

# Demo chat rooms and messages (idempotent)
docker compose exec -u www-data laravel-app php artisan db:seed --class=ChatDemoSeeder

# Logs (Laravel logs live in the laravel-app-data-logs volume)
docker compose exec laravel-app tail -f storage/logs/laravel.log
docker compose logs -f laravel-app queue scheduler reverb
```

- **Composer packages** are installed as your host user, so files stay yours: `docker compose exec -u 1000:1000 -e COMPOSER_HOME=/tmp/composer laravel-app composer require …`

### Dependencies (no lock files in git)

`composer.lock` and `package-lock.json` are not versioned (`.gitignore`). They are resolved from `composer.json` / `package.json` when the containers run:

| Where | What happens |
|---|---|
| `laravel-app` boot | When `laravel-app/composer.lock` or `vendor/` is missing, the first replica resolves them (under the release lock) as the owner of the project folder, so the files stay yours |
| `vue3-frontend` boot | `npm install` resolves `package.json` into the `node_modules` volume and writes `vue3-frontend/package-lock.json` |
| Image builds | Every build resolves from scratch and ignores any host lock file; production builds fail on known advisories (`composer audit`, `npm audit --audit-level=high`) |

The version floors in `composer.json` / `package.json` are the versions this stack was tested with, so a fresh resolve never goes below them. To move to the newest allowed releases: delete the lock file and restart the container (`rm laravel-app/composer.lock && docker compose restart laravel-app queue scheduler reverb`), or rebuild the images with `--no-cache`. Two builds on different days can resolve different patch versions: run the test suite after a rebuild.
- **Scheduled tasks** run in the `scheduler` service: `presence:close-stale` every 5 minutes, `exchange-rates:fetch` hourly and `passport:purge` daily.
- **Queue:** the `queue` service works the Redis queue (mail, exchange-rate fetches and their retries). Chat events are broadcast immediately and don't use the queue. After changing job or mail code: `docker compose restart queue`.
- **When to restart Reverb:** only after changing `config/reverb.php` or the `REVERB_*` values (`docker compose restart reverb`).

---

## Notes

<<<<<<< HEAD
- **Guzzle stays on 7.x.** Laravel Reverb 1.x requires `guzzlehttp/psr7 ^2`; move back to Guzzle 8 once a Reverb release supports psr7 3.
- **Before going to production:** set `APP_ENV=production`, use your own Reverb keys, restrict `REVERB_ALLOWED_ORIGINS`, put a password on Redis, serve everything over HTTPS (`REVERB_PUBLIC_SCHEME=https`), and review `composer audit`.
- **Never commit the `.env` files:** they hold the database password, the Reverb secret and SMTP credentials.
- Used opus 5.5.
=======
- **Reverb on PHP 8.6.** PHP 8.6 made `unserialize('')` emit a warning, and Reverb (1.14.0, and its main branch) unserializes a missing field on the metrics messages its nodes exchange. Laravel turns the warning into an exception, so with several Reverb nodes presence channels broke (no roster across nodes, members dropped right after joining). `app/Reverb/PubSubIncomingMessageHandler.php` fixes it without touching `vendor/`; `tests/Feature/RealtimeScalingTest.php` starts failing on purpose once Reverb fixes it upstream, which is the signal to delete the override.
- **Redis client: predis.** PHP 8.6 images no longer ship PECL, and no stable phpredis release builds on PHP 8.6 yet (6.3.0 fails, 6.4.0 is a release candidate), so Laravel talks to Redis through `predis/predis`. When phpredis 6.4.0 is stable it can come back: `pie install phpredis/phpredis:^6.4` in both Dockerfiles and `REDIS_CLIENT=phpredis`.
- **PHP extensions** are built with [PIE](https://github.com/php/pie) (`ev`) and from the PHP sources (`mbstring`, which PHP 8.6 images no longer include). PIE downloads from GitHub; if a build hits GitHub's anonymous rate limit, pass `--secret id=github_token,env=GITHUB_TOKEN`.
- **Pinned versions:** PHP 8.6.0, PostgreSQL 19.0, Redis 8.12.1, nginx 1.31.10 (1.31.7 unprivileged in Kubernetes), Node 24.23.0, Composer 2.11.3. Bump tags deliberately: Redis and PostgreSQL cannot read data files written by a newer version. PHP and npm packages are not locked in git (see [Dependencies](#dependencies-no-lock-files-in-git)).
- **Before going to production:** use the Kubernetes setup ([deploy/k8s](deploy/k8s/README.md)) with `APP_ENV=production`, your own Reverb keys, `REVERB_ALLOWED_ORIGINS` restricted to your host, HTTPS everywhere, and secrets from a secret manager. Dependency audits (`composer audit`, `npm audit`) were clean at the time of this upgrade.
- **Never commit secrets:** `laravel-app/.env` and the Kubernetes `secrets/` folders are git-ignored. The root `.env` is tracked and only holds local development values; never put real credentials there.
>>>>>>> e25b5c5 (version_2_2: changes on docker stacks with the latest php8.6 fpm , postgres-alpine, nginx-alpine, node24 and do the changes for load balancer with pub/sub websocket and redis)
