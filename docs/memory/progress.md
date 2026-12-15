# Progress

Updated: 2026-12-15 · session: aws-predeploy-hardening-and-infra-restore — закрыты P0/P1 блокеры деплоя на AWS, восстановлена и очищена инфраструктура Terraform/CD под `groq`, прогнаны полный backend-сьют и контейнерные проверки

## Сейчас

На `main` (в локальном коммите после сессии):

- **AWS-инфраструктура и деплой:** восстановлены и очищены два варианта деплоя — без Terraform на одном EC2 (`docker-compose.prod.yml`, `docker/Caddyfile`, `docs/deployment.md`, `NUXT_ALLOW_LOCAL_CSP="false"`, `LLM_PROVIDER="groq"`, опциональный `{$LIVEKIT_DOMAIN}` в Caddy) и полный кластер (`infra/`, `.github/workflows/cd.yml`, `scripts/*`, `.env.production.example`) без `STRIPE_*`/`SENTRY_DSN`/`NUXT_PUBLIC_LEGAL_*`/`CloudWatchMetricPublisher` с `LLM_PROVIDER="groq"`. В `docker-compose.yml` для `web` убраны `NUXT_PUBLIC_LEGAL_*` и добавлен `NUXT_ALLOW_LOCAL_CSP="true"`.
- **Backend и `PRIVACY.md`:** `DatabaseSeeder` больше не создаёт демо-пользователя `test@example.com` при `app()->isProduction()`; `ProductionSanityCheck` + `dev-defaults.php` проверяют dev-ключи Reverb (`kirie-local-key`/`kirie-local-secret`), а в web-рантайме (`!runningInConsole()`) запрещают пустые `LIVEKIT_API_SECRET`/`VOICE_INTERNAL_SECRET` и `MAIL_MAILER=log`; в `AnalyzeVoiceSessionMistakes` `$timeout` поднят до `420` (и `retry_after` в `config/queue.php` до `480`); в `PRIVACY.md` уточнены 90-дневная очистка `assessments.raw_data.{transcript,dialogue}` и хранение `mistakes.user_utterance` до удаления аккаунта.
- **Frontend:** `LOCAL_FULL_PROFILE_CONNECT_SRC` вынесен в `frontend/shared/csp.ts` и включается только при `NUXT_ALLOW_LOCAL_CSP=true` (в prod CSP нет `localhost`/`127.0.0.1`); добавлен `cache-control: no-cache, no-store, must-revalidate` на `/**`; удалён неиспользуемый `runtimeConfig.public.livekit`; `echo.ts` безопасно подбирает порт Reverb (`443`/`80`); `ensureCsrfCookie()` в `csrf-fetch.ts` проверяет `response.ok`; `frontend/Dockerfile` выровнен на Node `22`.
- **Voice Agent:** `groq` возвращён первым в `KNOWN_DIALOGUE_PROVIDERS` (`agent/dialogue.py`), `reasoning_effort="low"` ограничен reasoning-моделями, добавлена `validate_dialogue_config()`; `assert_production_config()` в `agent/agent.py` проверяет `DEEPGRAM_API_KEY`, `LIVEKIT_URL`, `LIVEKIT_API_KEY != "devkey"`, диалоговый конфиг и loopback в `BACKEND_INTERNAL_URL`; в `agent/session.py` добавлен `@session.on("error")` для `/fail` + shutdown при невосстановимых сбоях, `TURN_DRAIN_TIMEOUT_SECONDS` поднят до `16.0`; в `agent/Dockerfile` добавлены `PYTHONUNBUFFERED=1`, `EXPOSE 8081`, `HEALTHCHECK`; в `agent/requirements.txt` SDK ограничен `<1.9.0`; в `test_dialogue_config.py` добавлен явный `asyncio` event loop для `AgentSession` в `livekit-agents 1.8.13`.
- **Image verification (`scripts/verify-images.sh`):** передаются синтетические `LIVEKIT_API_SECRET`, `VOICE_INTERNAL_SECRET`, `MAIL_MAILER=resend`, `RESEND_API_KEY` для проверки API-образа в production-режиме.

## Проверено

- **Backend:** `php artisan lighthouse:validate-schema` — PASS; полный сьют `php artisan test --compact` в PHP 8.5 контейнере (`ai_language_coach-api` против `coach_mysql` / `coach_redis`) — **617 passed, 3199 assertions**; `cd backend && ./vendor/bin/pint --test` — PASS.
- **Frontend:** `cd frontend && npm run codegen && git diff --exit-code -- app/types/graphql.ts` — PASS (без diff); `npm run typecheck` — PASS (`2134ms`); `npm run build` — PASS.
- **Containers:** `./scripts/verify-images.sh` — PASS (`api`, `web`, `agent` собраны; `/up -> 200`, `POST /graphql -> 200`, `web / -> 200`, `agent imports ok: livekit-agents 1.8.13`).
- **Voice Agent:** `python -m unittest discover -s . -p "test_*.py"` внутри `ai-language-coach-agent:verify` — **143 passed, 0 skipped, 0 errors**.
- **Compose overlay:** `docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile full config` — PASS (`NUXT_ALLOW_LOCAL_CSP="false"`, `LLM_PROVIDER="groq"`, `REDIS_CLIENT="phpredis"`).
- **Scripts:** `bash -n scripts/{migrate-ecs,deploy-livekit,smoke-test}.sh` — PASS.

## Дальше

1. Выбран старт без Terraform на одном AWS EC2 (`t4g.medium`/`t4g.large` в `ap-northeast-1`) по `docs/deployment.md`: поднять инстанс, открыть порты `80/tcp`, `443/tcp`, `7881/tcp`, `7882/udp`, привязать DNS (`APP_DOMAIN` и опционально `LIVEKIT_DOMAIN`), заполнить `.env.production` (включая `GROQ_API_KEY`, `DEEPGRAM_API_KEY`, `DEEPSEEK_API_KEY`, `RESEND_API_KEY`) и запустить `docker compose --env-file .env.production -f docker-compose.yml -f docker-compose.prod.yml --profile full up -d`.
2. При желании позже перейти на ECS/RDS/ElastiCache — использовать `infra/terraform/` + `.github/workflows/cd.yml`.

## Блокировано

- Нет (развёртывание на EC2 выполняется на стороне AWS-аккаунта пользователя).
