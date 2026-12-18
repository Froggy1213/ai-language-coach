# Deployment

Two paths are supported, and they share the same three images. Pick one; the
application is identical either way.

| Path | Use it when | Entry point |
|---|---|---|
| **Single Docker host (EC2 production)** | one EC2 / Docker host running the full Compose stack with co-hosted LiveKit and automated GitHub Actions OIDC + SSM CD | [`docker-compose.prod.yml`](../docker-compose.prod.yml), [`.github/workflows/cd.yml`](../.github/workflows/cd.yml) |
| **AWS ECS Fargate (optional IaC)** | future multi-node deployment with RDS, ElastiCache, ALB, and standalone LiveKit | [`infra/README.md`](../infra/README.md) |

Everything below in sections 1–9 is the single-host path. Section 10 covers
automated CI/CD to EC2 via GitHub OIDC + AWS SSM (and the optional ECS IaC).

---

## 1. What runs where

| Service | Image | Role |
|---|---|---|
| `proxy` | `caddy:2.10-alpine` | TLS termination, one origin for SPA + API + Reverb |
| `web` | `ai-language-coach-web` | Nuxt 4 (SPA) served by Nitro on `:3000` |
| `api` | `ai-language-coach-api` | nginx + php-fpm on `:8080` (Lighthouse GraphQL) |
| `horizon` | `ai-language-coach-api` | `php artisan horizon` — queue worker |
| `reverb` | `ai-language-coach-api` | `php artisan reverb:start` — WebSocket subscriptions |
| `scheduler` | `ai-language-coach-api` | `php artisan schedule:work` — the retention purges |
| `mysql` | `mysql:8.4` | database, loopback-only |
| `redis` | `redis:7-alpine` | queues, cache, Lighthouse subscription registry |
| `minio` | `quay.io/minio/minio` | object storage **if** you are not using S3 |
| `livekit` | `livekit/livekit-server:v1.13.1` | media server **if** you are not running the separate node |
| `voice-agent` | `ai-language-coach-agent` | Python `livekit-agents` worker |

The same `api` image fills four roles; only the command differs. That is why a
bug in `backend/Dockerfile` is a bug in four services at once, and why
`scripts/verify-images.sh` builds and boots the image before a deploy rather than
during one.

## 2. Before the first `up`

- **Docker Engine 24+ with Compose 2.24+.** The overlay uses `!override` to
  replace LiveKit's published ports. Check with `docker compose version`.
- **DNS.** `APP_DOMAIN` must resolve to the host before the first start, or Caddy
  cannot obtain a certificate. Ports 80 and 443 must be reachable from the
  internet (80 is needed for the ACME HTTP challenge even though all traffic is
  then redirected to 443).
- **A voice setup.** Voice sessions need a media server the learner's browser can
  reach directly, which means a public address and a TURN relay for networks that
  block UDP. The recommended deployment is the dedicated node in `infra/livekit/`
  with `wss://livekit.example.com`; the bundled `livekit` service is a
  development server and has no TURN.
- **Provider keys** for Deepgram (speech-to-text & TTS), **Groq** (`GROQ_API_KEY`, primary dialogue LLM with `LLM_PROVIDER=groq`), **OpenRouter** (`OPENROUTER_API_KEY`, async CEFR assessment, mistake analysis, goal review, and scenario drafting — or override back to direct DeepSeek via `*_PROVIDER=deepseek` and `DEEPSEEK_API_KEY`), and **Resend** (`RESEND_API_KEY`, verification & password-reset email).

If you run `livekit` on the same EC2 host as the rest of the stack (single-host production without Terraform):
- Open EC2 Security Group ports: `80/tcp`, `443/tcp+udp` (Caddy TLS/ACME), `7881/tcp` (WebRTC ICE/TCP), and `7882/udp` (WebRTC muxed UDP).
- Point two DNS A records (`APP_DOMAIN` and `LIVEKIT_DOMAIN`) to the EC2 public IP and set `LIVEKIT_URL=wss://$LIVEKIT_DOMAIN` and `LIVEKIT_PUBLIC_URL=wss://$LIVEKIT_DOMAIN` (`docker/Caddyfile` already enables the `{$LIVEKIT_DOMAIN}` block; comment it out only if deploying with an external LiveKit node and leaving `LIVEKIT_DOMAIN` empty).

## 3. Configuration

```bash
cp .env.production.example .env.production
```

Fill in every value marked `REQUIRED`. Values written `${VAR:?message}` in
`docker-compose.prod.yml` are refused by Compose until they are set, so the
configuration is validated before anything starts rather than at the first
request. Generate the three secrets that must not be reused from development:

```bash
php artisan key:generate --show          # APP_KEY   (run in backend/)
openssl rand -hex 32                     # VOICE_INTERNAL_SECRET
openssl rand -base64 40                  # LIVEKIT_API_SECRET (must be 32+ chars)
openssl rand -hex 16                     # REVERB_APP_KEY / REVERB_APP_SECRET
```

`APP_KEY` signs sessions, cookies and signed URLs. Rotating it logs every learner
out and invalidates every signed URL, so generate it once and keep it with your
backups.

`.env.production` is git-ignored and holds every secret the deployment has.

`FRONTEND_URL` is the browser-facing origin used for email verification and
password-reset links; on this path it is `https://$APP_DOMAIN`.

## 4. First deploy

```bash
# 1. Build the images on the host (they are not pulled from a registry yet).
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full build api web voice-agent

# 2. Start the database and cache first, so the migration below has somewhere to go.
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full up -d mysql redis

# 3. Create the schema and load the grammar catalogue.
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  run --rm api php artisan migrate --force
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  run --rm api php artisan db:seed --class=GrammarPointSeeder --force

# 4. Start everything that serves traffic (add `livekit` and `voice-agent` if co-hosted on this EC2 instance).
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full up -d \
  api horizon reverb scheduler web proxy
```

Two notes on step 3:

- `DatabaseSeeder` skips creating `test@example.com` when `APP_ENV=production`, but running `GrammarPointSeeder` explicitly with `--class=GrammarPointSeeder --force` keeps production seeding minimal and explicit.
- `GrammarPointSeeder` is safe to re-run: it refreshes titles in place and writes
  one `uncategorized` sentinel per configured language. Without it the roadmap
  generator has no catalogue to build from.

`--force` is required on both commands, and not only on `migrate`: in production,
`migrate` and `db:seed` ask for interactive confirmation, `run --rm` has no
terminal to answer with, and the command is cancelled with
`WARN Command cancelled.` — after a migration that already ran, which makes it
look like the seed succeeded.

## 5. Verify the deployment

```bash
# Health, in order of how much they prove.
curl -fsS https://coach.example.com/up                  # Laravel health route
curl -fsS -o /dev/null -w '%{http_code}\n' \
  -X POST https://coach.example.com/graphql \
  -H 'Content-Type: application/json' \
  -d '{"query":"{ __typename }"}'                       # GraphQL over the proxy

# The whole checklist, including GraphQL, LiveKit signaling, and webhook signature check.
# Pass --skip-turn when LiveKit is co-hosted on the same EC2 instance (no TURN/TLS :5349).
./scripts/smoke-test.sh --app-url https://coach.example.com \
                        --livekit livekit.example.com \
                        --skip-turn

# Container roles: every service should be "running" or "healthy".
# The --env-file and --profile full flags are not optional here — Compose
# interpolates `${VAR:?}` for every subcommand and `voice-agent` depends on `api`
# (defined in profile `full`).
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full ps
```

Only ports 80 and 443 are public. The API (`127.0.0.1:8000`), the SPA
(`127.0.0.1:3000`), Reverb (`127.0.0.1:8081`), MySQL and MinIO stay bound to
loopback in production too, which is deliberate: they are useful for
`curl`, a `mysql` client or a backup over SSH, and unreachable from the network.
That is also why the proxy, rather than a published port, is what serves
learners.

The browser suite in `e2e/` is **not** a production check: it signs in as
`test@example.com`, which must not exist in a deployment. Run it against the
local stack or a staging copy of it (see `e2e/README.md`). Against a staging
deployment behind a private CA, two flags make it usable:

```bash
E2E_BASE_URL=https://staging.example.com E2E_IGNORE_HTTPS=true \
  E2E_CHANNEL=chrome npx playwright test --project=chromium
```

Checking a WebSocket by hand through the proxy needs `--http1.1`. Over TLS,
`curl` negotiates HTTP/2 by default, and an `Upgrade` header is not a thing HTTP/2
can carry — the proxy answers `500 Internal server error.` and the failure looks
like a broken Reverb route:

```bash
curl -sk --http1.1 -i -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
  -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' \
  "https://coach.example.com/app/$REVERB_APP_KEY?protocol=7&client=js&version=8.6.0&flash=false"
# HTTP/1.1 101 Switching Protocols, X-Powered-By: Laravel Reverb
```

## 6. Upgrades

Automated upgrades run via [`.github/workflows/cd.yml`](../.github/workflows/cd.yml)
and [`scripts/deploy-ec2.sh`](../scripts/deploy-ec2.sh) on every green CI run on
`main` (see Section 10). The images bake the application code in — there are no
bind mounts — so a manual deploy is always "rebuild, migrate, then recreate":

```bash
git pull
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full build api web voice-agent
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  run --rm --no-deps api php artisan migrate --force
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  run --rm --no-deps api php artisan db:seed --class=GrammarPointSeeder --force
docker compose --env-file .env.production \
  -f docker-compose.yml -f docker-compose.prod.yml \
  --profile full up -d \
  mysql redis api horizon reverb scheduler web proxy livekit voice-agent
docker image prune -f
```

Horizon, Reverb and the scheduler pick up new code only when their container is
recreated, which `up -d` does after an image change. A `restart` is not a deploy.

## 7. Backups

Everything that matters lives in three volumes: `mysql_data`, `minio_data` (if
used) and `caddy_data` (certificates — cheap to reissue, still annoying to lose).

```bash
docker exec coach_mysql sh -c \
  'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction "$MYSQL_DATABASE"' \
  | gzip > backup-$(date +%F).sql.gz
```

Do this on a schedule, and copy the result **off the host**: a backup that lives
on the machine it backs up is not a backup.

## 8. What this path deliberately does not cover

- **TURN/TLS for WebRTC.** Learners behind a restrictive network need a TURN
  relay on 5349. `infra/livekit/` provisions it; the bundled server cannot.
- **Off-host backups, monitoring and log shipping.** `docker compose --env-file
  .env.production -f docker-compose.yml -f docker-compose.prod.yml logs -f` is a
  terminal, not a log store: configure the Docker `awslogs` / CloudWatch log
  driver or ship container logs off-host.
- **Zero-downtime deploys.** `up -d` recreates containers, so a deploy has a few
  seconds of 502 through the proxy. Run two hosts behind a load balancer, or
  accept a short window.

## 9. Troubleshooting

| Symptom | Cause |
|---|---|
| Container exits immediately, log says `Production sanity check failed: SESSION_SECURE_COOKIE` | A development default reached production. The message names the setting; `ProductionSanityCheck` also refuses a committed `APP_KEY`, `LIVEKIT_API_SECRET` or `VOICE_INTERNAL_SECRET`. |
| Sign-in works, the next click returns 419 | The SPA and the API are on different origins, or `SANCTUM_STATEFUL_DOMAINS` does not list the browser's host. On loopback, `app/utils/backend-endpoint.ts` aligns the two automatically; behind a proxy they must be the same origin. |
| `http://[::1]:3000` loads a page whose requests all fail | Alignment makes the API origin match the page's hostname, so an IPv6-loopback page expects an API on `[::1]` — and the published ports are IPv4 loopback. Browse `localhost` or `127.0.0.1`. |
| The page loads but every asset 404s, or the SPA is served instead of the API | The proxy's path routing sent the request to the wrong service. `/graphql`, `/api/*`, `/sanctum/*` and `/up` belong to `api:8080`, `/app/*` and `/apps/*` to `reverb:8081`, everything else to `web:3000`. |
| `docker compose config` fails with `required variable ... is missing` | A value marked REQUIRED is empty in `.env.production`. That is the check working. |
| A container boots with a value that looks like a sentence | Compose does **not** strip inline comments in an env file: `KEY=value # note` sets the literal `value # note`. Keep the explanation on its own line, as `.env.production.example` does. |
| Certificate errors in the Caddy log | DNS for `APP_DOMAIN` does not point here yet, or port 80/443 is blocked. |
| Subscriptions never arrive | `reverb` is down, or `/app/*` is not routed to it. The browser console shows the failed WebSocket. |
| Retention purges never run | The `scheduler` service is not in the `up` list. |

## 10. Automated CI/CD (EC2 via GitHub OIDC + AWS SSM)

Production deploys automatically to the single EC2 host (`/opt/kirie` on
`kirie-prod-ec2`) without long-lived AWS keys or open SSH ports:

1. **CI ([`.github/workflows/ci.yml`](../.github/workflows/ci.yml)).** Runs on
   pushes to `main` and pull requests: Laravel MySQL/Redis test suite + Pint,
   Nuxt GraphQL codegen diff + typecheck + production build, Python agent
   `unittest` + `pytest`, and [`scripts/verify-images.sh`](../scripts/verify-images.sh).
   `composer audit --locked` and `npm audit --omit=dev` run with
   `continue-on-error: true` so dependency advisories stay visible in CI logs
   without blocking `CD` when lockfiles are pinned.
2. **CD trigger ([`.github/workflows/cd.yml`](../.github/workflows/cd.yml)).**
   Triggers automatically on `workflow_run` when `CI` completes with
   `conclusion == 'success'` on `main` (`push` in the same repo), or manually
   via `workflow_dispatch` (accepting an optional `ref` input defaulting to
   `main`). Concurrency group `cd-production` (`cancel-in-progress: false`)
   serializes deployments.
3. **OIDC + least-privilege IAM.** When `vars.AWS_DEPLOY_ENABLED == 'true'` and
   `secrets.AWS_ROLE_TO_ASSUME` is set, the `deploy` job requests a GitHub OIDC
   token (`id-token: write`, no `environment:` block so auto-deploy has no
   approval gate) and assumes `kirie-github-actions-ec2-cd`. Its trust policy
   requires `aud == sts.amazonaws.com` and
   `sub == repo:Froggy1213/ai-language-coach:ref:refs/heads/main`. Its inline
   policy `kirie-ec2-ssm-deploy` permits only `ssm:SendCommand` (scoped to
   `i-012504df015e69d4a` and `AWS-RunShellScript`), `ssm:GetCommandInvocation`,
   `ssm:ListCommandInvocations`, and `ec2:DescribeInstances`.
4. **Remote EC2 deploy ([`scripts/deploy-ec2.sh`](../scripts/deploy-ec2.sh)).**
   Verifies EC2 is `running`, dispatches an `AWS-RunShellScript` command to
   `/opt/kirie`, fetches and checks out `TARGET_SHA` detached without touching
   `.env.production` (while verifying `docker/Caddyfile` preserves
   `{$LIVEKIT_DOMAIN}`), builds `api`, `web`, and `voice-agent`, runs
   `php artisan migrate --force` and `db:seed --class=GrammarPointSeeder --force`,
   recreates all 10 serving containers, waits for every healthcheck, reloads
   Caddy, and prunes dangling images (`docker image prune -f` — volumes are
   never pruned).
5. **Post-deploy smoke check ([`scripts/smoke-test.sh`](../scripts/smoke-test.sh)).**
   Verifies `GET /up`, `POST /graphql` (`{ __typename }`), `GET /`,
   `https://$LIVEKIT_HOST/`, and unsigned webhook rejection (`401`) with
   `--skip-turn`.

### Repository configuration

- **Secret:** `AWS_ROLE_TO_ASSUME` — ARN of `kirie-github-actions-ec2-cd`
- **Variables:** `AWS_DEPLOY_ENABLED=true`, `AWS_REGION=ap-northeast-1`,
  `EC2_INSTANCE_ID=i-012504df015e69d4a`, `APP_DOMAIN=kirieai.xyz`,
  `LIVEKIT_HOST=livekit.kirieai.xyz`

The legacy/optional multi-node ECS Fargate IaC remains under [`infra/`](../infra/README.md).
