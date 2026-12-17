# Progress

Updated: 2026-12-17 · session: openrouter-async-default-and-predeploy-verify — асинхронный AI переведён на OpenRouter по умолчанию, исправлен проброс доменов прокси в `docker-compose.prod.yml`, обновлена документация и прогнаны все преддеплойные проверки

## Сейчас

На `main`:

- **Асинхронный AI (OpenRouter по умолчанию):** все 4 асинхронные роли (`analysis`, `mistake_analysis`, `goal_review`, `scenario_draft`) переключены на `openrouter` с моделью `deepseek/deepseek-chat` по умолчанию в `backend/config/assessments.php`, `.env.example`, `.env.production.example`, `backend/.env.example`, `docker-compose.yml`, `docker-compose.prod.yml`, `docs/deployment.md` и `README.md` (прямой `deepseek` сохранён через `*_PROVIDER=deepseek` и `DEEPSEEK_API_KEY`). Terraform-конфиги (`infra/terraform/`) не менялись, так как prod запускается на одном EC2 без Terraform.
- **Single-EC2 прокси и доки:** в `docker-compose.prod.yml` (`proxy.environment`) проброшены `LIVEKIT_DOMAIN` и `STORAGE_DOMAIN` для опциональных блоков `docker/Caddyfile`; в `docs/deployment.md` тег `livekit/livekit-server` выровнен на `v1.13.1`.
- **Предыдущая база (`909fb0b` / `a5c35be`):** prod-оверлей, Caddy, `ProductionSanityCheck`, CSP, `AnalyzeVoiceSessionMistakes` timeout, `groq` в `agent/dialogue.py` и `assert_production_config()` в `agent/agent.py` остаются на месте.

## Проверено

- **Backend:** `./vendor/bin/pint --test` — PASS; `php artisan lighthouse:validate-schema` — PASS; полный сьют `php artisan test --compact` в контейнере `ai-language-coach-api:verify` против `coach_mysql` / `coach_redis` — **617 passed (3199 assertions)**.
- **Frontend:** `npm run codegen && git diff --exit-code -- app/types/graphql.ts` — PASS (без diff); `npm run typecheck` — PASS (`1974ms`); `npm run build` — PASS (`1.87 MB`, `457 kB gzip`).
- **Containers:** `./scripts/verify-images.sh` — PASS (`api`, `web`, `agent` собраны; `/up -> 200`, `POST /graphql -> 200`, `web / -> 200`, `agent imports ok: livekit-agents 1.8.13`).
- **Voice Agent:** `python -m unittest discover -s . -p "test_*.py"` внутри `ai-language-coach-agent:verify` — **143 passed, 0 skipped**.
- **Compose overlay и скрипты:** `docker compose --env-file ... -f docker-compose.yml -f docker-compose.prod.yml --profile full config` — PASS; `bash -n scripts/{migrate-ecs,deploy-livekit,smoke-test,verify-images}.sh` — PASS.

## Дальше

1. На EC2-сервере (по `docs/deployment.md`): заполнить `.env.production` (включая `OPENROUTER_API_KEY`, `GROQ_API_KEY`, `DEEPGRAM_API_KEY`, `RESEND_API_KEY`, свежие `APP_KEY`, `LIVEKIT_API_SECRET`, `VOICE_INTERNAL_SECRET`, `REVERB_APP_KEY`/`REVERB_APP_SECRET`), запустить `docker compose --env-file .env.production -f docker-compose.yml -f docker-compose.prod.yml --profile full up -d`, прогнать `php artisan migrate --force`, `php artisan db:seed --class=GrammarPointSeeder --force` и `./scripts/smoke-test.sh`.

## Блокировано

- Нет (развёртывание на EC2 выполняется на стороне сервера пользователя).
