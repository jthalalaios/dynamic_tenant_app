# Kubernetes deployment

Kustomize manifests for running the platform horizontally scaled behind a load balancer, with
websocket pub/sub across Reverb replicas.

```
deploy/
├── docker/                    production images
│   ├── app.Dockerfile         PHP 8.6 FPM on Alpine 3.24 (~316 MB, uid 82): api, init, worker, scheduler, reverb
│   └── frontend.Dockerfile    Vue SPA built with Node 24, served by unprivileged nginx 1.31
└── k8s/
    ├── base/                  the app (portable: any Gateway API implementation)
    ├── components/
    │   ├── datastores/        in-cluster PostgreSQL 19 + Redis 8.12 (local / staging only)
    │   ├── envoy-gateway/     edge hardening for Envoy Gateway
    │   └── ip-allowlist/      client IP allow-list at the edge (SecurityPolicy)
    ├── overlays/
    │   ├── local/             kind: everything in the cluster, http://localhost:8088
    │   └── production/        TLS, managed datastores, registry images (template)
    └── scripts/
        ├── kind-up.sh         one command: cluster, Envoy Gateway, images, deploy
        └── generate-secrets.sh
```

## Architecture

```mermaid
flowchart LR
    U["Browsers"] -->|"HTTPS / WSS"| LB["Cloud load balancer<br/>(Service type LoadBalancer)"]
    LB --> GW["Envoy Gateway<br/>Gateway API<br/>IP allow-list"]
    GW -->|"/api"| API["api ×2..10<br/>nginx + PHP-FPM"]
    GW -->|"/app (websocket)"| RV["reverb ×2..6"]
    GW -->|"/"| FE["frontend ×2<br/>static SPA"]
    API -->|"publish event"| RVS["reverb Service"]
    WK["worker ×2..6"] -->|"publish event"| RVS
    RVS --> RV
    RV <-->|"pub/sub + presence"| R[("Redis")]
    API --> R
    WK --> R
    SC["scheduler ×1"] --> R
    API --> PG[("PostgreSQL")]
    WK --> PG
    SC --> PG
```

**Why each piece is the way it is**

| Concern | Decision |
|---|---|
| Load balancer | Gateway API + **Envoy Gateway**. ingress-nginx was retired by Kubernetes (maintenance ended March 2026), so it is not used. One origin serves `/api`, `/app` (socket) and `/`: no CORS, and the socket shares the page's TLS. |
| Websocket scale-out | `REVERB_SCALING_ENABLED=true`: every Reverb pod publishes to Redis and delivers what the others publish. Presence rosters are gathered from all pods (verified end to end on PHP 8.6 / Reverb 1.14, with the app's pub/sub handler fix: `app/Reverb/PubSubIncomingMessageHandler.php`). **No sticky sessions needed**: any pod can hold any socket. |
| Reverb capacity | `ext-ev` (epoll) is in the image; PHP's default `stream_select` stops at 1,024 sockets. The pod raises its `nofile` soft limit, which containerd 2.x sets to 1,024. |
| Migrations with N replicas | Init container `php artisan app:deploy`, serialized by a Redis lock: one pod migrates, the rest wait, then find nothing to do. The scaling indexes (users, clinic, shop: orders, order lines, products, trigram search) are built `CONCURRENTLY` (no write lock on a live table), and a failed build's invalid index is dropped and rebuilt on the next try. |
| Queue workers | At least two (HPA 2..6, spread across nodes, PDB `maxUnavailable: 1`): a node drain or one slow job never stops the queue. Redis hands each job to exactly one worker. |
| Scheduler | One replica (`Recreate`), and every task is `onOneServer()`, so overlapping pods never double-run a job. |
| Shared state | Cache, rate limits, ACL snapshots, locks, queue and sessions all live in Redis, so the API is stateless and scales freely. |
| Redis client | `predis/predis` (`REDIS_CLIENT=predis`). No stable phpredis release builds on PHP 8.6 yet (6.3.0 fails, 6.4.0 is an RC). Reverb's pub/sub uses its own async client either way. |
| PHP extensions | PHP 8.6 images no longer ship PECL or `mbstring`: `mbstring` is compiled from the PHP sources, `ev` is installed with [PIE](https://github.com/php/pie). |
| Token signing | Passport keys come from the Secret. Keys generated per pod would make a token issued by one pod invalid on the next. |
| Client IP | Envoy appends the client address to `X-Forwarded-For`, and Laravel trusts only its own hop (`TRUSTED_PROXIES`, X-Forwarded-For/-Proto only). Otherwise every user would share the load balancer's IP in the per-IP login limits. |

## Security

- **Pod Security `restricted`** enforced on the namespace: non-root, no privilege escalation, all
  capabilities dropped, `RuntimeDefault` seccomp, **read-only root filesystems** (writable
  `emptyDir` only for `storage/`, `bootstrap/cache/`, `/tmp`). No service account tokens.
- **NetworkPolicies**: default-deny ingress. Only the gateway reaches api/reverb/frontend, only
  publishers (api, worker, scheduler) reach Reverb's HTTP API, and only labelled clients reach
  PostgreSQL and Redis.
- **Websocket**: origin allow-list (`REVERB_ALLOWED_ORIGINS`, never `*`), per-connection client
  message rate limit, 10 KB message cap. Private and presence channels are authorized by the API
  (tenant + `chat.view` + room audience). Reverb's publish API (`/apps/*`) is never routed
  publicly and is signed with `REVERB_APP_SECRET`.
- **Edge** (Envoy): headers with underscores rejected (smuggling), escaped-slash normalisation,
  10s to send a request (slowloris), connection cap. In production: TLS, HTTP→HTTPS redirect, HSTS.
- **Client IP allow-list** at the gateway: only loopback and the listed addresses reach the app
  ([below](#ip-allow-list)).
- **API pod**: nginx executes only `public/index.php` (front controller), and `HTTP_PROXY` is
  stripped (httpoxy). **SPA**: strict CSP (`script-src 'self'`), `frame-ancestors 'none'`,
  nosniff, COOP.
- **Secrets** never live in git: `generate-secrets.sh` writes git-ignored files for local; in
  production the `app-secrets` Secret comes from your secret manager (External Secrets).

## IP allow-list

`components/ip-allowlist` adds an Envoy Gateway `SecurityPolicy` (`workspace-allowlist`): requests
from addresses not on the list get `403` from Envoy, before any pod sees them. Both overlays
include it:

| Overlay | Allowed | Why |
|---|---|---|
| `local` | `127.0.0.1/32`, `::1/128` | `kubectl port-forward` connects from inside the Envoy pod, i.e. from loopback: only this machine |
| `production` | loopback + `203.0.113.10/32` (placeholder) | Replace with your offices' / VPN egress addresses |

Set your list in the overlay's patch (single hosts `/32`, IPv6 `/128`):

```yaml
patches:
  - target: { kind: SecurityPolicy, name: workspace-allowlist }
    patch: |-
      - op: replace
        path: /spec/authorization/rules/0/principal/clientCIDRs
        value: ["127.0.0.1/32", "::1/128", "198.51.100.0/24"]
```

- **Which address counts.** The one the `envoy-gateway` component's `ClientTrafficPolicy`
  detects: with the LoadBalancer Service on `externalTrafficPolicy: Local`, the real client. Behind
  a CDN or another L7 proxy, raise `numTrustedHops` first, or every request would come "from" the
  proxy and the list would allow all or nothing.
- **Scope.** The policy targets the app's HTTPRoute, not the whole Gateway: cert-manager's ACME
  HTTP-01 challenge routes and the HTTP→HTTPS redirect stay reachable, so certificates still renew.
  Kubelet probes go to the pods directly and are not affected.
- **A public app:** remove the component from the overlay.
- The compose stack applies the same rule with `ALLOWED_IPS` (nginx and the Vite dev servers): see
  the [root README](../../README.md#network-access-ip-allow-list).

## Local cluster (kind)

Requires docker, [kind](https://kind.sigs.k8s.io/) ≥ 0.24 and kubectl.

```bash
deploy/k8s/scripts/kind-up.sh
kubectl -n envoy-gateway-system port-forward svc/<printed name> 8088:80
# http://localhost:8088 — admin@clinic.test / password

# 100k members (idempotent, ~20s)
kubectl -n workspace exec deploy/api -c php -- php artisan users:bulk-seed 100000
```

HPAs need [metrics-server](https://github.com/kubernetes-sigs/metrics-server). Without it they
keep the minimum replicas.

## Production

1. Build and push the images (CI). No lock files are versioned: each build resolves
   `composer.json` / `package.json` and fails on known advisories, so build releases with
   `--no-cache` and run the tests against the image you ship. PIE downloads the `ev` sources from
   GitHub; on shared CI runners pass a token so anonymous API rate limits never fail the build
   (optional):
   ```bash
   docker build -f deploy/docker/app.Dockerfile --secret id=github_token,env=GITHUB_TOKEN \
     -t registry.example.com/workspace/app:1.0.0 .
   docker build -f deploy/docker/frontend.Dockerfile \
     --build-arg VITE_REVERB_APP_KEY=<public key> -t registry.example.com/workspace/frontend:1.0.0 .
   ```
2. Edit `overlays/production/kustomization.yaml`: hosts, image names, DB/Redis endpoints, mail.
3. Provide the `app-secrets` Secret (keys in `overlays/local/secrets.example.env`, plus
   `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`).
4. `kubectl apply -k deploy/k8s/overlays/production`

**Migrations** run before new pods serve traffic, while old pods still do. Keep migrations
backwards compatible (expand, deploy, then contract in a later release).
The storefront release is: it only adds a table (`cart_items`), a nullable column
(`orders.customer_id`) and indexes, and flips existing chat rooms to live (old pods read that flag
per room, so they stop storing messages at once). Run `permissions:sync` (part of `app:deploy`) so
the shop roles get `shop.cart`.

## Capacity notes

- **PostgreSQL connections**: each API pod holds up to `PHP_FPM_MAX_CHILDREN` (16). At the HPA
  maximums that's 10 × 16 + 6 workers + the scheduler ≈ 167, under the in-cluster `max_connections=250`. Raise
  replicas beyond that only with a pooler (PgBouncer, or RDS Proxy).
- **FPM sizing**: static pool, ~50 MiB per worker. Change `PHP_FPM_MAX_CHILDREN` together with
  the php container's memory limit (1 GiB).
- **Websockets**: every connection is a socket on one Reverb pod and in the Envoy fleet. Scale
  Envoy (EnvoyProxy resource) and the `connectionLimit` with peak concurrent users. Scaling
  Reverb *down* drops sockets; clients reconnect and resync, and the HPA scales down slowly.
- **Redis**: one instance with `noeviction` (queued jobs must never be evicted). At larger
  scale split it in two: cache (`allkeys-lru`) and queue/pub-sub (`noeviction`, AOF).
