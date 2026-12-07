# Progress

Updated: 2026-12-07 · session: pre-deploy-security-hardening — полный pre-deploy security-аудит и исправление всех 4 High и 18 Medium находок

## Сейчас

На ветке `main` (в рабочей копии, без коммита) закрыты все **4 High** и **18 Medium** находки pre-deploy security-аудита по всем слоям проекта:

- **Backend — Auth, GraphQL и удаление аккаунта (H1, M1–M4):**
  - `backend/config/lighthouse.php`: `query_cache.enable` по умолчанию `false` (`LIGHTHOUSE_QUERY_CACHE_ENABLE`), защита от исчерпания диска/OPcache до `@guard`/`@throttle`.
  - `backend/app/Http/Middleware/RejectGraphQLBatching.php`, `backend/app/GraphQL/Subscriptions/SubscriptionRouter.php`, `backend/app/Providers/AppServiceProvider.php`, `backend/graphql/schema.graphql`, `backend/app/GraphQL/Queries/Mistakes.php`: запрещён GraphQL HTTP batching (HTTP 400 `BATCHING_NOT_SUPPORTED`), добавлен route-level rate limiting на `/graphql` и `/graphql/subscriptions/auth`, добавлен `@throttle` на ранее не защищённые мутации, ограничен вывод `mistakes(limit)` (по умолчанию 200, макс. 500).
  - `backend/app/GraphQL/Mutations/UpdatePassword.php`, `ResetPassword.php`, `backend/app/Privacy/AccountDeletionService.php`: ротация `remember_token`, отзыв `$user->tokens()->delete()`, очистка `password_reset_tokens` и чужих `sessions`, best-effort завершение активных комнат LiveKit (`deleteRoom()`) при удалении аккаунта.
  - `backend/app/GraphQL/Mutations/UpdateProfile.php`, `UpdateProfileValidator.php`: смена email требует `currentPassword` (`PASSWORD_MISMATCH` при отсутствии/несовпадении).
  - `backend/app/Providers/AppServiceProvider.php`: добавлен per-email rate limit поверх IP-лимита на `gql-login`, `gql-forgot-password`, `gql-reset-password`.
- **Backend — Домены, биллинг, AI и наблюдаемость (H2, M5–M7):**
  - `backend/app/Billing/VoiceAllowanceResolver.php`, `backend/app/Voice/VoiceSessionStarter.php`, `VoiceAgentDispatcher.php`: для in-flight сессий резервируется полный `max_session_seconds`, введён запрет параллельных сессий по разным субъектам (`VOICE_SESSION_ALREADY_ACTIVE`), в `jobMetadata()` передаётся `max_duration_sec` по остатку лимита минут.
  - `backend/app/GraphQL/Mutations/SubmitAssessment.php`, `CreateAssessmentUploadUrl.php`, `DraftCustomScenario.php`, `backend/config/voice.php`: добавлены `hasVerifiedEmail()` (`EMAIL_VERIFICATION_REQUIRED`), `hasGivenVoiceConsent()` на upload URL и дневные квоты (`daily_assessment_submit_limit`, `daily_assessment_upload_url_limit`, `daily_scenario_draft_limit`).
  - `backend/app/Observability/SentryEventScrubber.php`: расширен `SENSITIVE_KEYS` (`dialogue`, куки/CSRF/API-ключи), скрабятся `tags`/`user`, `scrubText()` покрывает JSON-массивы и объекты.
  - `backend/app/GraphQL/Mutations/ConfirmCustomScenario.php`, `backend/app/Mistakes/DeepSeekGoalReviewer.php`, `DeepSeekMistakeAnalyzer.php`, `backend/app/Assessments/DeepSeekCefrAssessor.php`: санитизация control chars, XML-обрамление `<scenario_context>`/`<transcript>` с защитой от breakout-тегов и лимиты длины/размера ответов LLM.
- **Voice Agent (`agent/`, H3, M8–M10 + H2):**
  - `agent/sentry_integration.py`: `include_local_variables=False`, расширено маскирование `*secret*`/`*key*`/`*token*`/`authorization`/`headers`/`dsn`/`raw_text`/`instructions`/`greeting_text`.
  - `agent/dialogue.py`, `agent/session.py`: жёсткий `LLM_MAX_COMPLETION_TOKENS` (250), скользящее окно истории (`VOICE_MAX_HISTORY_MESSAGES=20`), лимит реплик (`VOICE_MAX_TURNS=40`), таймаут тишины (`VOICE_IDLE_TIMEOUT_SECONDS=180`), поддержка `max_duration_sec` из `job.metadata` для `lesson`/`scenario`.
  - `agent/backend.py`, `agent/agent.py`: `allow_redirects=False` для `X-Internal-Secret`, prod startup sanity checks (`assert_production_config()`).
  - `agent/Dockerfile`, `agent/requirements.txt`: зафиксирован `python:3.11.11-slim-bookworm`, подняты нижние пороги (`aiohttp>=3.11.16,<4.0` и др.).
- **Frontend (`frontend/`, M11 + M3):**
  - `frontend/nuxt.config.ts`, `frontend/server/plugins/csp.ts`: добавлены HSTS (prod) и строгий CSP без `'unsafe-inline'` в `script-src` с per-response SHA-256 хэшированием inline-скриптов Nuxt (`importmap`, `window.__NUXT__`, theme bootstrap).
  - `frontend/app/pages/settings/account.vue`, `useAuth.ts`, `documents.ts`, `strings.ts`, `types/graphql.ts`: добавлено поле текущего пароля при смене email и перегенерированы GraphQL-типы.
- **Infra, Docker и CI/CD (H4, H1-выравнивание, M11–M18):**
  - `infra/terraform/livekit.tf`, `secrets.tf`, `infra/livekit/user-data.sh`: `LIVEKIT_API_KEY`/`LIVEKIT_API_SECRET` вынесены в отдельный секрет Secrets Manager, `hop_limit = 1`, `umask 077`.
  - `infra/terraform/ecs.tf`, `secrets.tf`, `elasticache.tf`, `docker-compose.prod.yml`: разделены ECS Task Roles (`ecs_laravel_task_role` vs `ecs_minimal_task_role`), изолированы секреты по ролям (в т.ч. `reverb`), добавлен `auth_token` / `--requirepass` для Redis, `LIGHTHOUSE_QUERY_CACHE_ENABLE=false`, `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/rds-global-bundle.pem`, `capabilities.drop = ["ALL"]`.
  - `backend/Dockerfile`, `backend/docker/nginx.conf`, `supervisord.conf`, `docker/Caddyfile`: добавлен RDS `global-bundle.pem`, security headers в nginx, `?Content-Security-Policy` в Caddy, запуск `api` контейнера от непривилегированного `www-data`.
  - `.github/workflows/ci.yml`, `cd.yml`, `scripts/deploy-livekit.sh`: минимальные `permissions`, `composer audit --locked` / `npm audit --omit=dev` в CI, деплой LiveKit через `--method ssm` и `StrictHostKeyChecking=yes` для SSH.

## Проверено

- **Backend:** `./vendor/bin/pint --test` — PASS; `php artisan lighthouse:validate-schema` — PASS; `php artisan test tests/Unit/GraphQL tests/Feature/Observability/SentryConfigurationTest.php tests/Feature/Assessments/DeepSeekCefrAssessorTest.php --compact` — PASS (33 tests, 188 assertions); проверка `ProductionSanityCheck` в `APP_ENV=production` для `reverb:start --help` и `schedule:work --help` с изолированными секретами — PASS.
- **Frontend:** `npm run codegen`, `npm run typecheck` (2142ms), `npm run build` — PASS; `git diff` подтвердил 0 захардкоженных японских строк вне `strings.ts`.
- **Voice Agent:** `python3 -m unittest discover -s . -p "test_*.py"` — PASS (154 tests, 16 host skips).
- **Infra:** `bash -n infra/livekit/user-data.sh scripts/deploy-livekit.sh` — PASS; проверка YAML (`ci.yml`, `cd.yml`, `docker-compose.prod.yml`) и структурная проверка `infra/terraform/*.tf` — PASS.

## Дальше

1. Запустить OrbStack/Docker, прогнать полный `cd backend && php artisan test --compact` (включая DB-тесты `VoiceAllowanceTest`, `StartVoiceSessionTest`, `AuthGraphQLTest`, `DeleteAccountTest`, `GraphQLSecurityHardeningTest`, `AssessmentGraphQLTest`, `CustomScenarioGraphQLTest`, `DeepSeekGoalReviewerTest`, `DeepSeekMistakeAnalyzerTest`) и `./scripts/verify-images.sh` (проверить сборку и запуск нерутового `ai-language-coach/api` и `ai-language-coach/agent`).
2. Прогнать `cd backend && composer audit --locked`, `cd frontend && npm audit --omit=dev`, `terraform fmt -check && terraform validate` (в окружении с сетью и установленным Terraform CLI), а также запинить commit SHA экшенов в `.github/workflows/*.yml` (отмечены `# TODO: pin to commit SHA`).
3. Сделать коммит изменений и прогнать CI (`ci.yml`).

## Открытые вопросы

- Внешние Stripe checkout, Resend с верифицированным доменом и раскатка Terraform на реальном AWS-аккаунте (включая включение S3+DynamoDB remote state в `infra/terraform/backend.tf`) ещё не выполнялись.

## Блокировано

- Полный прогон MySQL-тестов бэкенда, пересборка Docker-образов и онлайн `composer audit` / `npm audit` / `terraform validate` ограничены отсутствием Docker/MySQL, Terraform CLI и сетевого доступа в текущей среде.

## Прошлая сессия

- 2026-12-07 — `email-verification-gating`: гейтинг голосовых сессий и Stripe checkout по подтверждённому email (`EMAIL_VERIFICATION_REQUIRED`, `EmailVerificationGate.vue`).
- 2026-12-02 — `email-verification-password-reset-polish`: локализованный японский шаблон писем Kirie (`email.blade.php`), `PasswordChangedNotification`, проброс Resend в `docker-compose.yml`.
- 2026-12-02 — `adaptive-voice-assessment`: адаптивное 2-минутное голосовое интервью, быстрый старт и авто-калибровка уровня.
