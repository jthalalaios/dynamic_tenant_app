# Workspace: multi-theme clinic & shop platform

One **Laravel 13** API and one **Vue 3** single-page app that serve two branded products from the same codebase:

- **Clinic** (`doctor` theme): patients, appointments, check-in (doctors for everyone while on duty, patients for their own visits), reports.
- **Shop** (`marketplace` theme): a public storefront with a cart, customer checkout and "My orders", plus products, stock, orders and sales insights for staff.

Both share authentication, role-based access control, team administration, a real-time chat (Laravel Reverb) and branded, bilingual (English / Greek) emails. Everything runs with one `docker compose up`.

---

## Contents

- [Highlights](#highlights)
- [Architecture](#architecture)
- [Getting started](#getting-started)
- [Configuration](#configuration)
  - [Network access (IP allow-list)](#network-access-ip-allow-list)
- [Features](#features)
  - [Workspaces and sign-up](#workspaces-and-sign-up)
  - [Authentication](#authentication)
  - [Roles and permissions](#roles-and-permissions)
  - [Clinic](#clinic)
  - [Shop](#shop)
  - [Administration](#administration)
  - [Live chat](#live-chat)
  - [Branded emails](#branded-emails)
  - [Pictures and uploads](#pictures-and-uploads)
  - [Themes, languages and time zones](#themes-languages-and-time-zones)
  - [Frontend data layer](#frontend-data-layer)
- [API overview](#api-overview)
- [Project structure](#project-structure)
- [Scaling and Kubernetes](#scaling-and-kubernetes)
- [Development](#development)
- [Notes](#notes)

---

## Highlights

- **Two products, one codebase.** The tenant type (`doctor` / `marketplace`) picks the menu, the features, the colours, and the email templates.
- **One workspace per theme.** Everyone who signs up joins *Acme Clinic* or *Acme Market* as a **Member** (chat, plus their own visits in the clinic, or their own cart and orders in the shop); administrators promote them.
- **Everyone lands on Home.** After signing in, signing up or confirming the email, users land on the home page with their full menu (Home first, then every page their roles open); its main button opens the first of those pages and is named after it ("Open Dashboard" for staff, "Open Shop" for a shop member).
- **Fine-grained permissions.** 34 permissions in 11 groups, roles editable from the UI, plus per-record policies (a patient acts on their own visits only). The API enforces them and tells the UI what each user may do with each row, so users only see actions they can take.
- **Real-time chat without history.** Rooms with audiences (everyone, admins only, specific roles), presence, typing indicators and mute and lock moderation. Messages are delivered live and never stored, except in **Announcements**, which keeps its history.
- **A shop anyone can browse.** Guests browse the paginated catalogue and fill a cart kept in the browser; checking out needs an account, and the cart follows them into it (merged on sign-in or sign-up). Customers' carts live on the server, so they follow the account across devices.
- **Branded emails.** Verification and password-reset emails are designed per theme, sent as the organization, and written in the recipient's language.
- **Load-balanced Docker stack.** nginx balances the API across PHP-FPM replicas and websockets across Reverb nodes (Redis pub/sub), and two queue workers share the jobs. Migrations run on every boot, once across replicas (a release lock), and every service is health-checked.
- **Closed by default.** Only this machine and the addresses in `ALLOWED_IPS` reach the stack (nginx and the Vite dev servers); Kubernetes applies the same allow-list at the gateway. Everyone else gets `403`.
- **Built for 100k+ users.** Indexed, column-selective queries (trigram indexes behind every "contains" search, an index behind every list's sort and every foreign key); paginated API resources; dashboards computed in one aggregate query per table; keyset-paginated chat directory; Redis for cache, queue, sessions, rate limits and websocket fan-out; Kubernetes manifests behind a Gateway API load balancer ([deploy/k8s](deploy/k8s/README.md)).
- **Multi-currency and card payments.** EUR base currency, per-user display currency with correct decimals per currency (JPY 0, KWD 3), hourly exchange rates, and a pluggable payment provider (Stripe by default) for orders and visit fees.
- **Pictures for every member and product.** Uploads are validated before decoding, re-encoded to WebP at fixed sizes (metadata stripped), deduplicated per workspace and served by nginx with immutable caching. Limits live in one place (`.env`) and reach nginx, PHP and Laravel when the containers start.
- **Predictable frontend state.** Every table is a Pinia store (rows, page, filters) with race-free requests, so a table comes back where you left it, and its page and filters live in the URL (shareable, survive reloads).
- **Tested.** 250 backend feature tests (Pest), strict TypeScript with vue-tsc, including checks for unknown components.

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
        Queue["queue × QUEUE_REPLICAS<br/>queue:work"]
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
| `nginx` | Edge load balancer: the API (FastCGI) across the `laravel-app` replicas, websockets (`/app/*`) across the `reverb` replicas, uploaded pictures (`/storage/*`) straight from disk. Both upstreams re-resolve through Docker DNS, so scaling needs no reload. Its config is a template rendered from `NGINX_*` env values on every start, and it only answers clients on the [allow-list](#network-access-ip-allow-list) | `8080` |
| `laravel-app` | PHP-FPM API, `API_REPLICAS` containers (default 2). On boot each one takes a release lock shared by the replicas and runs the release once: dependencies if missing, Passport keys, migrations, permission sync, seed on first boot. Then FPM starts | via nginx |
| `queue` | Redis queue workers, `QUEUE_REPLICAS` containers (default 2): mail, broadcasts, exchange-rate fetches, picture pruning. Each job runs on exactly one worker; recycled hourly | – |
| `scheduler` | `schedule:work`: `presence:close-stale` every 5 minutes, `exchange-rates:fetch` hourly, `passport:purge` daily (all `onOneServer`) | – |
| `reverb` | WebSocket servers (`REVERB_REPLICAS`, default 2), same image as `laravel-app`; Redis pub/sub connects them | via nginx |
| `vue3-frontend` | Vite dev server for the SPA (runs as the unprivileged `node` user; same allow-list as nginx) | `5173` |
| `postgres` | PostgreSQL 19 | `127.0.0.1:5438` |
| `redis-alpine` | Redis (password protected, AOF): cache, queue, sessions, rate limits, Reverb pub/sub | `127.0.0.1:6379` |
| `vue3-doctor`, `vue3-market` | Optional standalone single-theme frontends (`--profile standalone`) | `5174`, `5175` |

`laravel-app` only reports *healthy* once the release has succeeded and PHP-FPM is listening; nginx, `queue`, `scheduler` and `reverb` wait for that. Scale at runtime with `docker compose up -d --no-recreate --scale laravel-app=3 --scale reverb=3 --scale queue=3`.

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

4. Open **http://localhost:5173**. From another computer, add its address to `ALLOWED_IPS` first ([Network access](#network-access-ip-allow-list)).

On first boot the database is migrated and seeded with demo data: the accounts below, a product catalogue, and `DEMO_BULK_MEMBERS` (100,000) chat members **in each workspace**, everyone and every product with a generated picture (about 30 seconds). Every demo account's password is `password`:

| Workspace | Email | Roles |
|---|---|---|
| Acme Clinic | `admin@clinic.test` | Administrator + Doctor |
| Acme Clinic | `doctor@clinic.test` | Doctor |
| Acme Clinic | `reception@clinic.test` | Receptionist |
| Acme Clinic | `patient@clinic.test` | Member, linked to a patient record (sees and checks in their own visits) |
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
| `API_REPLICAS`, `REVERB_REPLICAS`, `QUEUE_REPLICAS` | PHP-FPM and Reverb containers behind nginx, and queue workers (default 2 each) |
| `ALLOWED_IPS` | Extra clients allowed in, as IPs / CIDRs, comma separated (empty = this machine only); see [Network access](#network-access-ip-allow-list) |
| `VITE_API_URL`, `VITE_PORT` | Where the SPA reaches the API (e.g. `http://localhost:8080/api`) |
| `VITE_APP_THEMES`, `VITE_THEME_HOSTS` | Themes offered by the multi-theme SPA; theme per hostname |
| `TENANCY_THEMES` | Themes the backend serves (empty = all) |
| `AUTH_VERIFY_EMAIL` | Require email verification before using the app (`true`) |
| `FRONTEND_URL_DOCTOR`, `FRONTEND_URL_MARKETPLACE` | Only when the standalone frontends run: where emailed links point |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Reverb credentials (the key is public; keep the secret private) |
| `REVERB_PUBLIC_HOST`, `REVERB_PUBLIC_PORT`, `REVERB_PUBLIC_SCHEME` | Where browsers open the websocket (nginx) |
| `REVERB_ALLOWED_ORIGINS` | Browser origins (hosts) allowed to open a socket (`localhost`; never `*` outside local experiments) |
| `UPLOAD_MAX_FILE_SIZE_MB` | Largest picture, checked by Laravel (`10`) |
| `UPLOAD_MAX_REQUEST_SIZE_MB` | Largest request body: nginx `client_max_body_size` and PHP `post_max_size` / `upload_max_filesize` (`12`; keep it above the file limit) |
| `PHP_MEMORY_LIMIT` | PHP memory limit (`256M`; decoding a 25 MP picture needs ~100 MB) |
| `MEDIA_DISK` | Where pictures are stored (`public`: served by nginx; `s3` for several hosts) |
| `DEMO_BULK_MEMBERS` | Chat members per workspace seeded on the first boot, with pictures (`100000`; `0` = none) |
| `NGINX_SERVER_NAME`, `NGINX_FASTCGI_READ_TIMEOUT` | nginx `server_name` (`localhost`) and API response timeout (`60s`) |

All upload limits are applied when the containers start, with no rebuild: nginx renders `configuration/nginx/templates/default.conf.template` with `envsubst`, and PHP reads `${PHP_*}` in `configuration/app_conf/php/uploads.ini`. Change `.env`, then `docker compose up -d`.

### Network access (IP allow-list)

The stack answers only **this machine** and the addresses you list. Anyone else is refused before the app sees the request.

```bash
# root .env: single hosts and CIDR ranges, IPv4 or IPv6, comma separated
ALLOWED_IPS=192.168.1.20,10.8.0.0/24,2001:db8::7
docker compose up -d          # applied at start, no rebuild
```

| Where | How |
|---|---|
| nginx (API, websockets, pictures) | `configuration/nginx/entrypoint.d/05-ip-allowlist.sh` runs before the templates are rendered and writes `allow …; deny all;` rules, which the server block includes. Refused clients get `403 {"code":"ip_not_allowed"}`. |
| Vite dev servers (`5173`–`5175`) | `vue3-frontend/vite/ipAllowlist.ts` checks each TCP connection, so page loads, modules and the hot-reload websocket are all covered. Refused connections are closed without an answer. |
| Kubernetes | An Envoy Gateway `SecurityPolicy` at the edge (component `deploy/k8s/components/ip-allowlist`); see [deploy/k8s](deploy/k8s/README.md#ip-allow-list). |

- **"This machine"** is `127.0.0.1`, `::1` and the Docker network's gateway. A browser on this machine reaches a published port through `docker-proxy`, so it arrives from the gateway address. Remote clients keep their own address (Docker NATs them through), so the list decides for them.
- **Fails closed.** An entry that is not an IP or CIDR stops nginx and Vite from starting, instead of silently allowing more than intended. `0.0.0.0/0,::/0` opens the stack to everyone, explicitly.
- **Docker Desktop (macOS / Windows):** every connection arrives from the VM's gateway, so the stack can't tell clients apart there; restrict access with the host firewall instead.
- PostgreSQL and Redis are published on `127.0.0.1` only, so they are never reachable from the network, list or not.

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
| `MEDIA_MAX_MEGAPIXELS` | `25` (larger pictures are refused from their header, before decoding) |
| `MEDIA_WEBP_QUALITY` | `82` |
| `MEDIA_TENANT_QUOTA_MB` | `5120` (stored picture bytes per workspace; `0` = unlimited) |
| `MEDIA_PRUNE_GRACE_MINUTES` | `15` (an unused picture is deleted only after this long untouched) |
| `AWS_*` | Only with `MEDIA_DISK=s3`: `AWS_BUCKET`, `AWS_DEFAULT_REGION`, `AWS_URL` (bucket or CDN URL), keys (or an IAM role) |

Docker passes the database, Redis (`REDIS_CLIENT=predis`, cache / queue / sessions on Redis), Reverb and theme settings into the containers, and those override `laravel-app/.env`.

---

## Features

### Workspaces and sign-up

- **One workspace per theme.** Each theme has a single workspace, configured by slug: *Acme Clinic* (clinic) and *Acme Market* (shop). If a workspace is missing, it's created on demand together with its system roles.
- **Sign-up** asks for name, email, password and theme. The new user joins that theme's workspace as a **Member** (chat; in the clinic also their own visits once staff link them to their patient record), and the form says which workspace they're joining. An administrator then promotes them on the Team page.
- **Closed workspaces.** Sign-ups are refused while the workspace is deactivated.
- **Data isolation.** Every model is scoped to its workspace by a global tenant scope, applied before route model binding, so records of another workspace are a 404.

### Authentication

- **Tokens.** Bearer tokens from Laravel Passport personal access tokens (12-hour lifetime by default). The API never redirects.
- **Account endpoints:** login, sign-up, logout, current session (`/auth/me`), and profile (time zone, language).
- **Email verification.** The signed link opens the frontend of the account's theme. Until it's verified, the user can only reach their own session pages. Resending is rate-limited and reports mail outages clearly. The waiting page unlocks by itself once the link is opened in another tab, on another device, or when the tab regains focus.
- **Where you land.** Sign-in returns you to the page you were sent from when your account may open it (`?redirect=`, same-app paths only), otherwise to Home. Unconfirmed accounts land on the "verify your email" notice; confirming the link in the signed-in browser unlocks the app at once and *Continue* opens Home, with the full menu.
- **Password reset.** The link is themed per account, and when the request comes from a standalone frontend it only acts on accounts of that theme.
- **Rate limits** on authentication, the API, verification emails and chat messages.

### Roles and permissions

All permissions are defined in `config/permissions.php` and synced to the database on every boot. Administrators implicitly hold every permission available to their theme.

| Group | Permissions |
|---|---|
| Common | `users.*`, `roles.*`, `chat.view`, `chat.mute`, `chat.manage` |
| Clinic | `patients.*`, `appointments.*` (including `appointments.check-in`: any visit, `appointments.self`: own visits, and `appointments.pay`), `presence.toggle`, `reports.view` |
| Shop | `products.*`, `orders.view/create/update/pay`, `marketing.view`, `shop.cart` (own cart and orders) |

System roles created for every workspace:

| Clinic | Shop | Access |
|---|---|---|
| Administrator | Administrator | Everything, including team and roles |
| Doctor | Store manager | Day-to-day work, plus `chat.mute`; doctors check in anyone |
| Receptionist | Sales associate | Front-line work, chat; receptionists book and reschedule, and check in only their own visits |
| Member | Member | Chat (self-registered users); clinic members also check in, undo or cancel their own visits; shop members shop with their own cart and orders (`shop.cart`, which store managers and sales associates hold too) |

On upgrade, a migration removes `appointments.check-in` from existing workspaces' system Receptionist roles, and `permissions:sync` grants them the new `appointments.self`. The same sync grants the new `shop.cart` to the existing shop system roles that hold it by default (custom roles are left alone).

Administrators can create custom roles from a permission matrix. System roles can't be deleted or have their admin flag changed. The last active administrator can't be removed or demoted. Permissions are cached per user and invalidated per workspace the moment roles change.

### Clinic

- **Dashboard** (doctors and administrators: `appointments.check-in`): today's numbers (scheduled, waiting, checked in, staff online) and the live check-in queue, with check-in and undo on each card.
- **Home page, by role.** Everything shown is real data from the API; the page has no sample patients or made-up numbers.
  - Doctors and administrators see today's queue and live numbers (waiting, checked in, patients).
  - Any other signed-in clinic account (receptionist, member) sees only their own upcoming visits.
  - Guests see neither.
- **Patients:** search, create, edit and soft-delete. Staff can link a record to a member account by its sign-in email (**Linked account**), at most one record per account. That account becomes the patient's self-service login.
- **Appointments:** booking, rescheduling and a status workflow (scheduled → checked in → in progress → completed, or cancelled / no-show, and checked in → scheduled to undo a check-in), with the allowed transitions computed by the API.
- **Check-in rules** (`AppointmentPolicy`, enforced by the API):

  | Who | Check in / undo | Cancel |
  |---|---|---|
  | Doctor, Administrator (`appointments.check-in`) | Any visit, while **online** | Any visit |
  | Receptionist | Only their own visits | Any visit (`appointments.update`) |
  | Member (patient) | Only their own visits, no need to be online | Their own visits |

  Every appointment the API returns carries `abilities` (`check_in`, `undo_check_in`, `cancel`) for the current user, combining their rights with the status workflow. The dashboard, the appointments table, My visits and the home page show only the buttons the user can actually use, so nobody sees a check-in option for someone else's visit unless they're a doctor. The generic status endpoint can't be used to bypass the rule either.
- **My visits** (`/clinic/my-visits`): the patient's own upcoming and past visits, with check-in, undo and cancel (with confirmation). Staff notes are hidden from patients.
- **Visit fees:** an optional fee and currency per appointment, collected by card. The fee is locked once paid or while a payment is pending.
- **Presence:** an online/offline (on-duty) switch with a heartbeat; stale sessions are closed by the scheduler every 5 minutes, and a "who's online" team view.
- **Reports:** appointment totals by status and by reason over a chosen period, plus fees collected (in EUR).

### Shop

**Storefront (everyone)**

- **Catalogue** (`/shop`, public): the shop's active products, server paginated (12 per page), with search (name or SKU), category and "in stock only" filters, all kept in the URL. Home shows the first in-stock products in its carousel. Cards show the product picture, price (with the approximate amount in the viewer's currency) and stock (*In stock*, *Only N left*, *Sold out*).
- **Cart** (`/cart`, navbar badge with the item count):
  - **Guests** (and accounts still confirming their email) keep the cart in the browser (`localStorage`): adding to it never needs an account. Quantities are capped by the stock (and 99 per product, 50 products per cart, like the API).
  - **Customers** (`shop.cart`: members, sales associates, store managers, administrators) keep it on the API (`cart_items`, one row per product), so it follows the account across devices. Every change answers with the whole cart.
  - **Checking out needs an account.** A guest's *Check out* offers to create an account or sign in and brings them back to the cart. The guest cart is **merged** into the account's as soon as it can use one (sign-in, sign-up, or email confirmed): quantities add up, capped by the stock; products no longer for sale are skipped, so an outdated browser cart never blocks signing in.
  - Lines that can no longer be bought as they stand (taken off sale, short of stock) are flagged and must be fixed before checking out; deleted products drop out by themselves.
  - The subtotal is shown in the viewer's display currency, converted the way checkout will (unit price rounded once, times the quantity).
- **Checkout** turns the cart into a **pending order** billed to the customer (name and email from the account), in their display currency, and empties the cart, in one transaction: stock is locked, checked and taken by the same code as staff orders. Two checkouts of the same cart (double click, two tabs) never place two orders: cart changes are serialized per account and the second finds the cart empty. Nothing is reserved while products sit in a cart.
- **My orders** (`/market/my-orders`, `shop.cart`): the customer's own orders (newest first, with their lines), paid by card or cancelled while pending and unpaid (the stock goes back on sale). Another customer's order answers 404. Staff see every order, customers' included, on the Orders page, so the menu shows *My orders* to customers only.

**Back office (staff)**

- **Dashboard:** products, active products, units in stock, low-stock items, today's orders, pending orders and revenue (two aggregate queries in all), plus recent orders and a low-stock list.
- **Products:** catalogue with SKU, category, price, currency, stock and active flag. Prices are entered with the currency's own decimals.
- **Orders:** placing an order checks stock and bills in the chosen currency (products in other currencies are converted at the current rate, and the EUR total and rate are kept on the order); orders can be paid by card; the status workflow is pending → paid → shipped → delivered, or cancelled. Actions are colour-coded pill buttons, and cancelling asks for confirmation.
- **Insights:** best-selling products by units and revenue.

### Administration

Shared by both themes:

- **Team:** invite and edit members (new members get a verification email), assign roles and deactivate members.
- **Roles and permissions:** create and edit roles with a grouped permission matrix.

### Live chat

Real-time team chat, built on Laravel Reverb and Laravel Echo.

**Rooms**

| Room | Who can enter | History |
|---|---|---|
| **Global** (default) | Everyone in the workspace. It can't be deleted, and its audience can't be changed. | None: live room |
| **Announcements** | Everyone reads; only administrators can post (locked room) | **Kept** (the only room that keeps history) |
| Admins | Administrators only | None: live room |
| Doctors / Store managers | That role, plus administrators | None: live room |
| Custom rooms | Everyone, admins only, or specific roles | None: live room |

The demo seeds no other rooms (the old *Front desk* and *Sales floor* demo rooms are removed by migrations), and posts its demo messages in Announcements only.

- **Live rooms** (`chat_rooms.keeps_history = false`: every room except Announcements, and every room created later):
  - Messages are delivered over the websocket and never written to the database. There's no history to load, no unread marker to store, and no rows piling up.
  - Clients keep what arrived during the session (up to 200 messages per room). The room shows a **Live** tag and says that messages aren't saved.
  - Lock, mute and rate-limit rules apply as usual.
  - For one day, only the author and room of each live message are kept in Redis (never the text), so moderators can still take a message off everyone's screen (`DELETE /chat/rooms/{room}/live-messages/{id}`, same hierarchy as for stored messages).
  - Live message IDs are milliseconds × 1000 plus an atomic Redis counter: unique across API replicas, increasing over time, and safe as JavaScript numbers.
  - On upgrade, a migration makes every existing room but Announcements live and deletes the messages and read markers they had kept.

- **Room management.** Users with `chat.manage` create and edit rooms. Administrators can set any audience; other room managers can only open rooms to everyone or to roles they hold.
- **Access is enforced everywhere.** A room outside your audience is a 404 in the room list, the message history, the members list and by message ID. Its websocket channels refuse you too, so its messages never reach you.

**Messaging**

- Live delivery and typing indicators through presence channels.
- **Members panel: who is here now.** It lists only the people who have the room open (the room's presence channel, cluster wide, updated live as they come and go): you first, then administrators, then by name. The search filters that online list instantly, without a request, and never pulls in the workspace's offline members (100k+ of them). Very busy rooms render the first 200 matches; typing a name narrows them.
- Unread badges per room, and a total on the navigation link (live rooms count what arrived during the session).
- In Announcements (the room that keeps history), older messages load as you scroll up. Messages are grouped by author and day, and there's a "new messages" jump button.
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

### Pictures and uploads

- **Where:** every user has a profile picture (Settings, the navbar, the Team page) and every product has a picture (Products page). Members with `users.update` set team members' pictures; `products.update` sets product pictures. New records take a picture in the same dialog: it is uploaded right after the record is created.
- **Validated before decoding**, on the client (instant feedback, no wasted upload) and again on the API: the format is sniffed from the content (JPEG, PNG, WebP, GIF; SVG and anything else refused, whatever its name or Content-Type), at most `UPLOAD_MAX_FILE_SIZE_MB`, at least 64 px per side for avatars and 200 px for products, and at most 25 megapixels read from the header, so a small file that expands to gigabytes of pixels (a "pixel bomb") is never decoded.
- **Re-encoded, never stored as sent:** each picture is decoded with GD, turned upright from its EXIF orientation, and written as WebP variants (avatars: 96, 256, 512 px squares; products: 160 px thumbnail, 640×480 card, up to 1600 px). The original bytes, EXIF/GPS metadata and anything appended to the file never reach the disk.
- **Stored once:** identical pictures in a workspace share one stored copy (sha256), so 100,000 seeded members cost about 4 MB. Each stored picture gets a new ULID directory, so its URLs never change content and are cached for a year (`Cache-Control: immutable`).
- **Cleaned up:** a replaced or removed picture is deleted once nothing references it and it has been untouched for 15 minutes (`media:prune`, hourly, and a delayed job), so a concurrent identical upload can never lose its file. A soft-deleted product keeps its picture.
- **Limits:** 10 uploads per minute and 100 per hour per user, a storage quota per workspace, and uploads need a verified email.
- **Served by nginx** from `storage/app/public` (`/storage/…`): only image extensions, `nosniff`, a sandboxing CSP, no PHP. With several hosts (Kubernetes), set `MEDIA_DISK=s3`: URLs then point at the bucket or its CDN.

### Themes, languages and time zones

- **Multi-theme app.** Guests choose a theme; signing in locks it to the account's workspace type.
- **Standalone apps.** Set `VITE_APP_THEME` or `VITE_THEME_HOSTS`. Each request then sends `X-App-Theme`, so sign-in and password reset only act on accounts of that theme.
- **Per-theme look.** Each theme has its own palette (clinic blue, shop red and amber) and a favicon recoloured to match.
- **Languages.** English and Greek throughout, in both the UI and the API messages.
- **Time zones.** Each user's own, otherwise the browser's or the workspace's. The API stores UTC and returns ISO-8601 dates in the viewer's time zone.

### Frontend data layer

Every server-paginated table (team, patients, appointments, my visits, products, orders, my orders) is backed by a **Pinia list store** (`src/stores/lists`), built by one factory, `defineListStore`:

- **State that survives navigation.** The store holds the rows, the page, the page size and the filters, so going back to a table shows it at once, where you left it; a page older than 15 seconds is refreshed underneath.
- **Race-free requests.** A newer request aborts the one in flight (`AbortController`), so fast typing or paging can never show an older answer. Aborted requests never raise an error toast.
- **Mutations keep the cache right.** `create` and `remove` reload the page, so the next row moves up; `update` and row actions (check-in, status changes, pictures) swap the API's copy of the row in place. Deleting the last row of the last page steps back to the new last page.
- **The URL is part of the state.** `useListTable` binds a store to PrimeVue's lazy `DataTable` and mirrors page, page size and filters in the query string (`/admin/users?page=40&role_id=3`). Shared links, reloads and back / forward restore the table; defaults are left out, so plain URLs stay plain. Search inputs are debounced (300 ms) and capped at 100 characters.
- **Pagination** shows first / previous / pages / next / last, a localised range (`16–30 of 100,003`) and a page-size picker (15, 30, 50).
- **Roles** are a small cached store (`useRolesStore`) shared by the Roles page and the Team page's role filter and picker; changing a role marks the team list stale (rows show role names).
- **Small first load.** Home is the only eager page; every other page is a lazy chunk, and the framework (Vue, router, Pinia, i18n) ships in its own long-lived `vendor-vue` chunk, so a release only invalidates the app chunks.
- **The cart** is its own store (`useCartStore`): one interface for the views whether the cart lives in the browser (guests) or on the API (customers), with the guest-to-account merge on every session it can use.
- **Clean sign-out.** Signing out, an expired session, or another account signing in on the same tab clears every list and the roles; changing your time zone marks the lists stale (the API renders wall times in it).

---

## API overview

The API is versioned under `/api/v1`. Responses are JSON, and errors carry a machine-readable `code` where it's useful (e.g. `chat_muted`, `email_unverified`).

| Prefix | Endpoints |
|---|---|
| `GET /app` | Public bootstrap: served themes, workspace names, languages, features, currencies |
| `GET /exchange-rates` | Public: latest EUR-based rates for the supported currencies, with a `stale` flag |
| `GET /shop/products` | Public: the shop's active products, paginated (`search`, `category`, `in_stock`, `ids` for a guest cart refresh, `per_page`) |
| `/payments` | `{payment}` (status: staff see any, customers only the payments they started), `POST webhooks/{provider}` (provider-signed, no token) |
| `/auth` | `login`, `register`, `forgot-password`, `reset-password`, `email/verify/{id}/{hash}`, `me`, `logout`, `profile`, `email/resend`, `profile/avatar` (`POST` multipart `image`, `DELETE`) |
| `/admin` | `users`, `roles` (REST), `users/{user}/avatar` (`POST`, `DELETE`), `permissions` |
| `/doctor` | `dashboard`, `patients` (+ `account_email` link), `appointments` (+ `check-in`: `POST` check in, `DELETE` undo; `cancel`, `status`, `payments`), `my/appointments` (`?when=upcoming\|past`), `presence` (+ `online`, `heartbeat`, `offline`, `team`), `reports/summary` |
| `/marketplace` | `dashboard`, `products` (+ `image`: `POST`, `DELETE`), `orders` (+ `status`, `payments`), `insights/top-products`; customers (`shop.cart`): `cart` (`GET`, `DELETE`; `items/{product}`: `PUT {quantity}`, `DELETE`; `merge`, `checkout`, all with optional `currency`), `my/orders` (+ `{order}`, `payments`, `cancel`) |
| `/chat` | `rooms` (+ `read`, `messages`, `live-messages/{id}`), `messages/{id}`, `members`, `mutes` |
| `POST /broadcasting/auth` | Websocket channel authorization (same token and workspace checks) |

---

## Project structure

```
.
├── docker-compose.yml       # development stack (load balanced, see above)
├── configuration/
│   ├── app_conf/          # PHP 8.6 dev image (Dockerfile, entrypoint.sh, php/uploads.ini: env-driven limits)
│   ├── fronted_conf/      # Node 24 dev image for the SPA
│   ├── nginx/templates/   # edge load balancer (API + websockets + /storage), rendered from NGINX_* on start
│   ├── nginx/entrypoint.d/ # 05-ip-allowlist.sh: ALLOWED_IPS → allow / deny rules at start
│   └── postgres/          # upgrade-major.sh (PostgreSQL major upgrades of the compose volume)
├── deploy/
│   ├── docker/            # production images (PHP 8.6 Alpine app, static SPA on nginx)
│   └── k8s/               # Kustomize: base, components, overlays (local kind, production)
├── laravel-app/
│   ├── app/
│   │   ├── Authorization/       # roles, permission registry, cache, sync
│   │   ├── Policies/            # per-record rules (AppointmentPolicy: who may check in / undo / cancel a visit)
│   │   ├── Tenancy/             # tenant scope/context, themes, workspaces
│   │   ├── Media/               # uploads: ImageProcessor (GD → WebP), MediaLibrary, MediaPruner, demo pictures
│   │   ├── Services/            # Auth, Admin, Doctor, Marketplace, Chat
│   │   ├── Mail/Branding/       # per-theme email brand + copy
│   │   ├── Notifications/Auth/  # branded verify / reset emails
│   │   ├── Events/Chat/         # broadcast events
│   │   └── Http/                # controllers, requests, resources, middleware
│   ├── config/            # permissions.php, tenancy.php, branding.php, reverb.php, media.php
│   ├── database/          # migrations, factories, seeders (demo data)
│   ├── lang/{en,el}/      # API + email wording
│   ├── resources/views/mail/
│   ├── routes/            # api.php, channels.php, web.php, console.php
│   └── tests/Feature/     # Pest test suite
└── vue3-frontend/
    ├── vite/              # ipAllowlist.ts: the dev server's client allow-list
    └── src/
        ├── api/           # typed HTTP client + endpoints (abortable list requests)
        ├── stores/        # auth, user, access, preferences, theme, presence, chat, currency, cart, uploads, roles
        │   └── lists/     # defineListStore + users, patients, appointments, my visits, products, orders, my orders
        ├── composables/   # useListTable (DataTable + URL), forms, notifications, payments
        ├── services/      # theme, realtime (Echo)
        ├── themes/doctor|marketplace/   # theme-specific pages
        ├── views/         # auth, admin, chat, settings, errors
        ├── components/    # shared + chat components
        ├── config/        # navigation, editions (multi / standalone)
        └── locales/       # en.json, el.json
```

---

## Scaling and Kubernetes

The app is sized for workspaces with 100,000+ members. Measured on the compose stack with 200k seeded users (100k per workspace, each with a picture):

| Query | Plan | Time |
|---|---|---|
| Team list, page 1 (`/admin/users`) | index scan `users_tenant_name_id_index` | 0.2 ms |
| Team list, last page (offset 99,990) | deferred join: ids by index-only scan, then 15 rows | 12 ms (was 226 ms: seq scan + on-disk sort) |
| Team list total (`COUNT(*)`) | index-only scan, then cached in Redis | 12 ms once, then 0 |
| Search name / email `ILIKE '%…%'` | trigram GIN indexes (`pg_trgm`) | 9 ms |
| Role filter total (100k members) | parallel hash semi join, then cached in Redis | 39 ms once, then 0 |
| Pictures of a page | one `IN (…)` on `media` | 0.05 ms |
| "Is this picture still used?" (pruner) | `users_avatar_media_id_index` | 0.06 ms |
| Chat directory page, any depth (`/chat/members`) | keyset (cursor) on the same index | 0.4–0.6 ms (was 122 ms) |

End to end through nginx (warm, dev container without config caching), any Team page, including the last one, answers in 50–80 ms, of which ~45 ms is framework boot.

- **Queries** read only the columns the resources render, ordered by `(name, id)` so pages never overlap when names repeat.
- **Pagination**: offset pages with totals for the team table (deferred join, so the last page costs about the same as the first; the total is cached in Redis per workspace and filter and invalidated when members are added, removed or renamed, or roles change), cursor pages (`meta.next_cursor`, no `COUNT`) for the chat member directory API (`/chat/members`). The chat page itself lists only who is online, from the presence channel, so opening a room costs no directory query.
- **Clinic** (`2026_12_08_200100_add_clinic_scaling_indexes`, built `CONCURRENTLY` on PostgreSQL):
  - The patient list reads `(tenant_id, last_name, first_name, id)` in order. Its "contains" search over name, email and phone uses `pg_trgm` GIN indexes.
  - The appointment status filter uses `(tenant_id, status, scheduled_at)`.
  - A patient's own visits (`my/appointments`) and the patient filter use `(patient_id, scheduled_at)`.
  - `doctor_id` and `checked_in_by` are indexed, so deleting a user doesn't scan every appointment.
  - Lists sort with `id` as a tie-breaker, so pages never overlap.
  - The dashboard's patient total is cached in Redis per clinic and cleared when patients are added, deleted or restored.
  - Ownership checks read the already-loaded patient, so per-row `abilities` cost no extra queries.
- **Redis** holds every piece of shared state, so any number of API and Reverb processes can run side by side.
- **Seed test users**: `docker compose exec -u www-data laravel-app php artisan users:bulk-seed 100000` puts 100,000 members in **each** workspace (`--theme=doctor` for one), each with a picture from a pool of `--avatars=120` generated ones (`0` = no pictures). Idempotent: reruns top up to N and re-use the stored pictures; refuses production without `--force`. Planner statistics are refreshed right after the insert, so the set-based role and picture assignments stay linear. Every seeded member's password is `password`.

**Kubernetes**: production images (`deploy/docker/`) and Kustomize manifests (`deploy/k8s/`) run the API, Reverb, workers, scheduler and SPA as separate, autoscaled, hardened workloads behind a Gateway API load balancer (Envoy Gateway), with Redis pub/sub between Reverb pods. See **[deploy/k8s/README.md](deploy/k8s/README.md)**; `deploy/k8s/scripts/kind-up.sh` brings it all up on a local kind cluster.

## Development

```bash
# Backend tests (in-memory SQLite, never touches the real database or its logs): 250 tests
docker compose exec laravel-app php artisan test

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

# Demo chat rooms and Announcements messages (idempotent)
docker compose exec -u www-data laravel-app php artisan db:seed --class=ChatDemoSeeder

# Demo pictures and bulk members on an existing database (idempotent: only fills what is missing)
docker compose exec -u www-data laravel-app php artisan db:seed --class=DemoTenantSeeder

# Delete pictures nothing uses any more (also hourly)
docker compose exec -u www-data laravel-app php artisan media:prune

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
- **Scheduled tasks** run in the `scheduler` service: `presence:close-stale` every 5 minutes, `exchange-rates:fetch` and `media:prune` hourly, and `passport:purge` daily.
- **Queue:** the `queue` workers (`QUEUE_REPLICAS`, default 2) work the Redis queue (mail, exchange-rate fetches and their retries, picture pruning); Redis hands each job to exactly one of them. Chat events are broadcast immediately and don't use the queue. After changing job or mail code: `docker compose restart queue`.
- **When to restart Reverb:** only after changing `config/reverb.php` or the `REVERB_*` values (`docker compose restart reverb`).

---

## Notes

- **Reverb on PHP 8.6.** PHP 8.6 made `unserialize('')` emit a warning, and Reverb (1.14.0, and its main branch) unserializes a missing field on the metrics messages its nodes exchange. Laravel turns the warning into an exception, so with several Reverb nodes presence channels broke (no roster across nodes, members dropped right after joining). `app/Reverb/PubSubIncomingMessageHandler.php` fixes it without touching `vendor/`; `tests/Feature/RealtimeScalingTest.php` starts failing on purpose once Reverb fixes it upstream, which is the signal to delete the override.
- **Redis client: predis.** PHP 8.6 images no longer ship PECL, and no stable phpredis release builds on PHP 8.6 yet (6.3.0 fails, 6.4.0 is a release candidate), so Laravel talks to Redis through `predis/predis`. When phpredis 6.4.0 is stable it can come back: `pie install phpredis/phpredis:^6.4` in both Dockerfiles and `REDIS_CLIENT=phpredis`.
- **PHP extensions** are built with [PIE](https://github.com/php/pie) (`ev`) and from the PHP sources (`mbstring`, which PHP 8.6 images no longer include). PIE downloads from GitHub; if a build hits GitHub's anonymous rate limit, pass `--secret id=github_token,env=GITHUB_TOKEN`.
- **Pinned versions:** PHP 8.6.0, PostgreSQL 19.0, Redis 8.12.1, nginx 1.31.10 (1.31.7 unprivileged in Kubernetes), Node 24.23.0, Composer 2.11.3. Bump tags deliberately: Redis and PostgreSQL cannot read data files written by a newer version. PHP and npm packages are not locked in git (see [Dependencies](#dependencies-no-lock-files-in-git)).
- **Before going to production:** use the Kubernetes setup ([deploy/k8s](deploy/k8s/README.md)) with `APP_ENV=production`, your own Reverb keys, `REVERB_ALLOWED_ORIGINS` restricted to your host, HTTPS everywhere, and secrets from a secret manager. Dependency audits (`composer audit`, `npm audit`) were clean at the time of this upgrade.
- **Never commit secrets:** `laravel-app/.env` and the Kubernetes `secrets/` folders are git-ignored. The root `.env` is tracked and only holds local development values; never put real credentials there.
