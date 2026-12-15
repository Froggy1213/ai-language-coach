# Progress

Updated: 2026-12-15 · session: aws-predeploy-hardening-and-infra-restore — закрыты P0/P1 блокеры деплоя на AWS, восстановлена и очищена инфраструктура Terraform/CD под `groq`, прогнаны полный backend-сьют и контейнерные проверки

## Сейчас

На `main` (в локальном коммите после сессии):

- **AWS-инфраструктура и CD (`infra/`, `.github/workflows/cd.yml`, `scripts/*`, `.env.production.example`):** восстановлены из `c7ae7a0^` и очищены от удалённых `STRIPE_*`, `SENTRY_DSN`, `NUXT_PUBLIC_LEGAL_*` и `CloudWatchMetricPublisher`; `voice-agent-worker` зафиксирован на `LLM_PROVIDER="groq"`, секреты агента сужены до `DEEPGRAM_API_KEY`, `GROQ_API_KEY`, `VOICE_INTERNAL_SECRET`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`. В `docker-compose.yml` для `web` убраны `NUXT_PUBLIC_LEGAL_*` и добавлен `NUXT_ALLOW_LOCAL_CSP="true"`.
- **Backend и `PRIVACY.md`:** `DatabaseSeeder` больше не создаёт демо-пользователя `test@example.com` при `app()->isProduction()`; `ProductionSanityCheck` + `dev-defaults.php` проверяют dev-ключи Reverb (`kirie-local-key`/`kirie-local-secret`), а в web-рантайме (`!runningInConsole()`) запрещают пустые `LIVEKIT_API_SECRET`/`VOICE_INTERNAL_SECRET` и `MAIL_MAILER=log`; в `AnalyzeVoiceSessionMistakes` `$timeout` поднят до `420` (и `retry_after` в `config/queue.php` до `480`); в `PRIVACY.md` уточнены 90-дневная очистка `assessments.raw_data.{transcript,dialogue}` и хранение `mistakes.user_utterance` до удаления аккаунта.
- **Frontend:** `LOCAL_FULL_PROFILE_CONNECT_SRC` вынесен в `frontend/shared/csp.ts` и включается только при `NUXT_ALLOW_LOCAL_CSP=true` (в prod CSP нет `localhost`/`127.0.0.1`); добавлен `cache-control: no-cache, no-store, must-revalidate` на `/**`; удалён неиспользуемый `runtimeConfig.public.livekit`; `echo.ts` безопасно подбирает порт Reverb (`443`/`80`); `ensureCsrfCookie()` в `csrf-fetch.ts` проверяет `response.ok`; `frontend/Dockerfile` выровнен на Node `22`.
- **Voice Agent:** `groq` возвращён первым в `KNOWN_DIALOGUE_PROVIDERS` (`agent/dialogue.py`), `reasoning_effort="low"` ограничен reasoning-моделями, добавлена `validate_dialogue_config()`; `assert_production_config()` в `agent/agent.py` проверяет `DEEPGRAM_API_KEY`, `LIVEKIT_URL`, `LIVEKIT_API_KEY != "devkey"`, диалоговый конфиг и loopback в `BACKEND_INTERNAL_URL`; в `agent/session.py` добавлен `@session.on("error")` для `/fail` + shutdown при невосстановимых сбоях, `TURN_DRAIN_TIMEOUT_SECONDS` поднят до `16.0`; в `agent/Dockerfile` добавлены `PYTHONUNBUFFERED=1`, `EXPOSE 8081`, `HEALTHCHECK`; в `agent/requirements.txt` SDK ограничен `<1.9.0`; в `test_dialogue_config.py` добавлен явный `asyncio` event loop для `AgentSession` в `livekit-agents 1.8.13`.
- **Image verification (`scripts/verify-images.sh`):** передаются синтетические `LIVEKIT_API_SECRET`, `VOICE_INTERNAL_SECRET`, `MAIL_MAILER=resend`, `RESEND_API_KEY` для проверки API-образа в production-режиме.

## Проверено

- **Backend:** `php artisan lighthouse:validate-schema` — PASS; полный сьют `php artisan test --compact` в PHP 8.5 контейнере (`ai_language_coach-api` против `coach_mysql` / `coach_redis`) — **617 passed, 3199 assertions**; `cd backend && ./vendor/bin/pint --test` — PASS.
- **Frontend:** `cd frontend && npm run codegen && git diff --exit-code -- app/types/graphql.ts` — PASS (без diff); `npm run typecheck` — PASS (`2134ms`); `npm run build` — PASS.
- **Containers:** `./scripts/verify-images.sh` — PASS (`api`, `web`, `agent` собраны; `/up -> 200`, `POST /graphql -> 200`, `web / -> 200`, `agent imports ok: livekit-agents 1.8.13`).
- **Voice Agent:** `python -m unittest discover -s . -p "test_*.py"` внутри `ai-language-coach-agent:verify` — **143 passed, 0 skipped, 0 errors**.
- **Scripts:** `bash -n scripts/{migrate-ecs,deploy-livekit,smoke-test}.sh` — PASS.

## Дальше

1. Авторизоваться в AWS (`aws login`), установить `terraform` (`brew install hashicorp/tap/terraform`) и проверить `terraform validate` / `plan`.
2. Заполнить `infra/terraform/terraform.tfvars` (регион, домен, email для алертов), выполнить `terraform apply` и заполнить секреты в AWS Secrets Manager (`GROQ_API_KEY`, `DEEPGRAM_API_KEY`, `DEEPSEEK_API_KEY`, `RESEND_API_KEY`, `APP_KEY`, `LIVEKIT_*`, `VOICE_INTERNAL_SECRET`, `REVERB_*`, пароли БД/Redis).
3. Выполнить `git push origin main` после готовности AWS OIDC/ECR/ECS, чтобы сработал `.github/workflows/cd.yml`.

## Блокировано

- Развёртывание в AWS ждёт от пользователя: `aws login` (локальные AWS-креды не настроены), установки `terraform` и параметров (`aws_region`, `app_domain`, `livekit_domain`, `budget_alert_emails`).
