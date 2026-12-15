# End-to-End (E2E) Smoke Test Suite

This suite provides real-browser smoke tests for the **AI Language Coach** platform using [@playwright/test](https://playwright.dev/).

It guards against full-stack integration defects that cannot be surfaced by backend unit/feature tests or mocked HTTP suites (e.g. README architectural decisions 20, 21, 26, 27, 34, 35: urql Vue injection issues, CORS channel-authorization omissions, Pusher/Echo envelope mismatches, and containerized environment variable drops).

---

## Architecture & Browser Requirements

- **Test Runner**: Playwright (`@playwright/test`).
- **Browser Execution**: Configured for Chromium (`workers: 1`, `fullyParallel: false` to avoid database session contention on the shared seeded user).
- **Browser Binary**: Playwright's own Chromium download is **not** installed on this machine, so the suite is run against the installed Google Chrome with `E2E_CHANNEL=chrome` (the config forwards it as `channel: 'chrome'`). Run it with:
  ```bash
  E2E_CHANNEL=chrome npx playwright test --project=chromium
  ```
  Without `E2E_CHANNEL=chrome` the run fails at browser launch, not in the application.

---

## Running Against Local Stack

### 1. Fully Containerized Stack (`docker compose --profile full`)

Ensure all 10 long-running containers are running and healthy (plus the one-shot `migrations` and `minio-init` containers, which exit after their job):
```bash
docker compose --profile full up -d
docker ps
```

Verify services:
- **Nuxt SPA**: http://127.0.0.1:3000
- **Laravel API**: http://127.0.0.1:8000
- **Reverb (WebSocket)**: 127.0.0.1:8081
- **MinIO**: 127.0.0.1:9000 / 9001
- **LiveKit Server**: 127.0.0.1:7880
- **MySQL 8.4**: 127.0.0.1:3306
- **Redis 7**: 127.0.0.1:6379

Run the tests:
```bash
# Run all E2E specs (Chrome; see "Browser Binary" above)
E2E_CHANNEL=chrome npx playwright test --project=chromium

# Run only @smoke tagged specs
E2E_CHANNEL=chrome npm run e2e:smoke

# Run with headed browser for interactive inspection
E2E_CHANNEL=chrome npm run e2e:headed

# Open HTML test report
npm run e2e:report
```

### 2. Hybrid Host Setup

If running infrastructure services in Docker and application runtimes on the host:
```bash
# Start background services
docker compose up -d mysql redis minio livekit voice-agent

# Backend runtime (in backend/)
php artisan serve
php artisan queue:work
php artisan reverb:start

# Frontend runtime (in frontend/)
npm run dev
```

From repository root, run:
```bash
E2E_CHANNEL=chrome npm run e2e:smoke
```

---

## Environment Overrides

The suite supports environment overrides via standard environment variables:

| Variable | Default | Purpose |
| :--- | :--- | :--- |
| `E2E_BASE_URL` | `http://localhost:3000` | Nuxt SPA frontend URL. The containerised stack answers on both `localhost:3000` and `127.0.0.1:3000` and the suite passes on either, because the SPA aligns its API origin with the hostname it was served from (`frontend/app/utils/backend-endpoint.ts`, README decision 58). The *hybrid* setup — `npm run dev` on the host — binds `localhost` (IPv6 `::1` on macOS) only, so `localhost` is the correct value there. |
| `E2E_CHANNEL` | `undefined` | Set to `chrome` to run against the installed Google Chrome instead of Playwright's bundled Chromium (which is not installed here). |
| `E2E_API_URL` | `http://127.0.0.1:8000` | Laravel GraphQL / REST API URL. |
| `E2E_IGNORE_HTTPS` | `undefined` | Set to `true` to accept a self-signed or private-CA certificate (e.g. a local HTTPS reverse proxy or staging deployment). Off by default, so a hostname mismatch in a public deployment is still a failure. |
| `CI` | `undefined` | When set to `true`, enables retry on failure (`retries: 1`) and forbids `.only`. |

Example:
```bash
E2E_CHANNEL=chrome E2E_BASE_URL=http://localhost:3000 npm run e2e:smoke
```

---

## Routes under test

The interface was redesigned (Japanese copy, new route map), so these are the
addresses the specs drive:

| Route | Screen |
| :--- | :--- |
| `/` | 今日 — the daily home screen; where sign-in lands |
| `/roadmap` | ロードマップ — the lesson rail, one `<li>` per lesson |
| `/talk`, `/talk/:cardId` | 会話 — the conversation screen; bare `/talk` resolves the current lesson and redirects to `/talk/:cardId` |
| `/reflect/:sessionId` | 振り返り — the post-conversation breakdown |
| `/session/:id` | redirect to `/reflect/:id` (legacy) |
| `/practice/:cardId` | redirect to `/talk/:cardId` (legacy) |
| `/review` | 復習 — spaced repetition |
| `/level` | レベル判定 — CEFR placement recording (replaced `/onboarding`) |
| `/onboarding` | redirect to `/level` (legacy) |
| `/settings` | 設定 — the hub: identity, sign-out, links to the settings screens |
| `/settings/account` | アカウント — name, email, password |
| `/settings/appearance` | 表示 — theme |
| `/settings/privacy` | データとプライバシー — voice consent, delete account |
| `/login`, `/register` | auth forms; sign-in submits `ログイン`, registration submits `アカウントを作成` |

Interface copy lives in `frontend/app/constants/strings.ts` (Japanese) and is the
source of truth for every string the specs assert; the *learning* content
(grammar titles, prompts, cheat sheets) stays English and comes from the API.

## What each spec pins

| Spec | What it is the guard for |
| :--- | :--- |
| `auth.spec.ts` | The guest bounce, a real sign-in, and sign-out from `/settings` |
| `console.spec.ts` | No uncaught exception, no console error and no `>= 400` `/graphql` response across login → 今日 → ロードマップ → レベル判定 |
| `roadmap.spec.ts` | The browser's own `Roadmap` response answers 200 (not just that the DOM looks right) and the lesson rail renders |
| `level.spec.ts` | The consent gate before the recording affordance, and the `/onboarding` → `/level` redirect |
| `review.spec.ts` | `/review` renders either the due queue or its documented empty state |
| `session-feedback.spec.ts` | A stranger's session id renders a clear not-found state rather than a spinner, including through the legacy `/session/:id` route |
| `settings.spec.ts` | The consent record, the sign-out control and the guarded deletion flow |
| `backend-hosts.spec.ts` | Every `/graphql` and `/sanctum/*` request stays on the hostname the SPA was served from, answers 200, and leaves the session cookie on that hostname (README decision 58 — the failure it guards against is a 419 on the first mutation, which looks like a broken login) |
| `global.setup.ts` | The single sign-in every other spec inherits |

---

## How the suite authenticates (and why not in every spec)

`e2e/global.setup.ts` is a Playwright **setup project**: it signs the seeded
learner in once (through `loginAsSeededUser`), saves the session to
`.auth/user.json`, and the `chromium` project reuses it (`storageState`). Only the
specs that are *about* the flow — `auth.spec.ts` (guest redirect, sign-in,
sign-out) and `console.spec.ts` (the console/network guard through the login
journey) — start from a clean context and sign in themselves with
`test.use({ storageState: { cookies: [], origins: [] } })`.

Sign-out now lives on `/settings`. `auth.spec.ts` is the spec that presses it, and
it does so on the session it created itself: `logout` invalidates only the session
that made the request, so the session every other spec inherits survives. No other
spec may press `ログアウト` for that reason.

This is not just speed. `login` is throttled at **ten attempts per minute** on
purpose (plan §7), so a suite where all specs authenticated on their own would
trip that guard on a second consecutive run and report a rate limit as an
application failure. A run performs three sign-ins, so back-to-back runs stay
well inside the limit. If you add a spec, use `gotoAsSeededUser(page, path)`
unless you are specifically testing authentication.

## Seeded Test Account

The tests rely on the pre-seeded account:
- **Email**: `test@example.com`
- **Password**: `password`

Helper function `loginAsSeededUser(page)` in `e2e/helpers.ts` provides a consistent login flow across tests.

---

## Tolerated external noise

`pusher-js` opens the Echo/Reverb WebSocket at bootstrap, so the browser logs a
failed WebSocket transport on every page when nothing is listening on the
configured Reverb port (8080). That message is external to the app and is the only
console error `trackPageErrors` filters out, matched by an exact
`ws://localhost:8080/app/…` signature; every other console error still fails a
spec. See `IGNORED_EXTERNAL_CONSOLE_ERRORS` in `e2e/helpers.ts`.

---

## Rebuilding the stack before running

The suite drives the **running** stack, and the `--profile full` images bake the
application code in — there are no bind mounts. After changing backend or
frontend code you must rebuild the image, not just restart the container:

```bash
DOCKER_BUILDKIT=0 docker compose build web api horizon reverb voice-agent
docker compose up -d
```

Forgetting this is exactly how a suite can look broken when the application is
fine: a stale API image served a GraphQL schema without the `User.email` field
the new SPA asked for, so every sign-in landed back on `/login` with
`Cannot query field "email" on type "User"`. The classic builder
(`DOCKER_BUILDKIT=0`) is used here because buildx needs to write outside the
workspace.

## Deliberate Non-Coverage

To keep the smoke suite fast, deterministic, and runnable without third-party vendor accounts:
1. **Physical Microphone / Audio Hardware**: Browser media permissions are evaluated through UI affordances and consent states rather than piping simulated audio hardware.
2. **Third-Party AI Vendor Calls**: External live pipelines (Deepgram STT transcription, DeepSeek LLM reasoning, Cartesia TTS voice generation) are deliberately not invoked in smoke runs to prevent billing and external network instability.
3. **Seeded Live Voice Session**: Live WebRTC voice sessions with real agent dispatch (`/talk/{cardId}`) require a live agent worker and audio stream lifecycle, which are exercised in dedicated voice integration harnesses rather than fast UI smoke tests.

---

## How to Add a Spec

1. Create a new spec file in `e2e/<feature>.spec.ts`.
2. Add `@smoke` to the test suite or test description:
   ```ts
   import { test, expect } from '@playwright/test';
   import { gotoAsSeededUser, trackPageErrors } from './helpers';

   test.describe('My Feature @smoke', () => {
     test('verifies key interaction', async ({ page }) => {
       const tracker = trackPageErrors(page);
       await gotoAsSeededUser(page, '/roadmap');
       // ... assertions
       tracker.assertClean();
     });
   });
   ```
3. **Page and console error tracking**: Use `trackPageErrors(page)` from `./helpers` instead of hand-rolling listeners. It registers listeners for `pageerror`, `console` errors, and `/graphql` responses with status >= 400, exposing `pageErrors`, `consoleErrors`, `failedGraphqlResponses` (plus `ignoredConsoleErrors` for the tolerated external Reverb transport message) along with an `assertClean()` method to assert that none occurred:
   ```ts
   const tracker = trackPageErrors(page);
   await gotoAsSeededUser(page, '/roadmap');
   tracker.assertClean();
   ```
4. Ensure the test is independent and leaves no corrupted state for subsequent tests. In particular, never press `ログアウト` or `アカウントを削除` on the inherited session.
5. Prefer exact strings over anchored regular expressions when asserting copy: `getByText(/^記録あり$/)` does **not** match a text node that keeps its template indentation, while `getByText('記録あり', { exact: true })` does. (Playwright's `toHaveText` normalizes whitespace; `getByText` with a regex does not.)
