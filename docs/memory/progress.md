# Progress

Updated: 2026-12-07 · session: open-source-simplification — очистка репозитория до чистого open-source проекта Kirie

## Сейчас

На ветке `main` (в рабочей копии, без коммита) завершена полная очистка коммерческой, облачной и prod-инфраструктурной обвязки:

- **Удалено:**
  - **Stripe-биллинг и монетизация:** `backend/app/Billing/`, `BillingInterval`, GraphQL-схема/мутации/запросы биллинга (`types/billing.graphql`), `StripeWebhookController`, модели `Subscription`/`StripeEvent` и 3 миграции, `config/billing.php`, `stripe/stripe-php`; на фронте — `/pricing`, `/settings/billing`, `/tokushoho`, `useBilling.ts`, `VoiceLimitGate.vue`, `plan-label.ts`, строки/ссылки и `e2e/pricing.spec.ts`.
  - **AWS/prod-инфраструктура и бенчмарки:** `infra/`, `docker/` (Caddy), `docker-compose.prod.yml`, `.env.production.example`, `docs/deployment.md`, `.github/workflows/cd.yml`, `scripts/deploy-livekit.sh`, `scripts/migrate-ecs.sh`, `scripts/smoke-test.sh`, `load/`, `benchmarks/`.
  - **Коммерческая наблюдаемость (Sentry и CloudWatch):** `backend/app/Observability/`, `ObservabilityServiceProvider`, `VoiceUsageReportCommand`, `config/observability.php`, `config/sentry.php`, `sentry/sentry-laravel`, `agent/sentry_integration.py`, `agent/test_sentry.py`, соответствующие переменные из `.env.example` и `docker-compose.yml`.
- **Сохранено без потерь:**
  - Доставка писем через Laravel Mail (`MAIL_MAILER=log` по умолчанию, опционально Resend через `MAIL_MAILER=resend` + `RESEND_API_KEY`).
  - Гейтинг по подтверждённому email (`EMAIL_VERIFICATION_REQUIRED` на бэкенде, `EmailVerificationGate.vue` на фронте).
  - Приватность и удаление аккаунта (`backend/app/Privacy/`, `/settings/privacy`, без шага отмены Stripe).
  - Полный учебный пайплайн: голосовой ассессмент, грамматический роадмап, уроки и ролевые сценарии в реальном времени (LiveKit + Deepgram + быстрая диалоговая LLM + DeepSeek async), SM-2 повторение, защитные лимиты сессий и локальный Docker-запуск (`docker-compose.yml`, `--profile full`).
- **Обновлена документация:** `README.md`, `AGENTS.md`, `PRIVACY.md`, `docs/design/README.md`, `e2e/README.md`, `e2e/settings.spec.ts`, `.gitignore`, `.github/workflows/ci.yml`.

## Проверено

- **Репо-аудит (grep):** чисто от ссылок на Stripe, billing, pricing, tokushoho, Sentry, `docker-compose.prod` и удалённые каталоги во всех подсистемах (остались только безобидные исторические комментарии и имя stdout-форматтера `build_cloudwatch_turn_log` в `agent/turn_metrics.py`).
- **Backend:** `LIGHTHOUSE_SUBSCRIPTION_STORAGE=array php artisan lighthouse:validate-schema` — PASS; `./vendor/bin/pint --test` — PASS; `backend/composer.lock` обновлён; полный сьют тестов бэкенда в Docker PHP 8.5 (`artisan test --compact`) — PASS (602 passed, 3092 assertions); `php -l` — 0 ошибок.
- **Frontend:** `npm run codegen`, `npm run typecheck` (1879ms), `npm run build` — PASS.
- **Voice Agent:** `python3 -m unittest discover -s . -p "test_*.py"` — PASS (133 tests OK, 16 skipped без host-плагинов LiveKit).

## Дальше

1. Сделать коммит изменений.
2. При желании дополнительно прогнать `./scripts/verify-images.sh`.

## Блокировано

Нет.

## Прошлая сессия

- 2026-12-07 — `pre-deploy-security-hardening`: закрыты все 4 High и 18 Medium находок pre-deploy security-аудита (CSP, rate limits, GraphQL batching, session/LLM caps, `currentPassword` при смене email).
- 2026-12-07 — `email-verification-gating`: гейтинг голосовых сессий по подтверждённому email (`EMAIL_VERIFICATION_REQUIRED`, `EmailVerificationGate.vue`).
