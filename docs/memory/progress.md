# Progress

Updated: 2026-12-02 · session: adaptive-voice-assessment — адаптивное 2-минутное голосовое интервью, быстрый старт и авто-калибровка уровня

## Сейчас

На ветке `main` реализованы и собраны в Docker-стеке два улучшения первичного определения уровня:

- **Backend (`backend/`):**
  - Добавлены enum'ы `VoiceSessionKind` (`lesson`, `scenario`, `assessment`) и `LevelSource` (`voice_interview`, `monologue`, `self_selected`, `skipped`, `calibrated`), зарегистрированные через `NativeEnumType` и зеркалированные в `backend/graphql/codegen-enums.graphql`.
  - `requestVoiceToken` принимает `assessment: Boolean` с 3-way XOR-валидацией (`PracticeSubject::assessment()`) и дневным лимитом интервью (`VOICE_ASSESSMENT_LIMIT_REACHED`, 3/день). `VoiceAgentDispatcher::jobMetadata()` передаёт `kind: "assessment"`, `max_turns: 5`, `max_duration_sec: 150`.
  - Добавлен внутренний эндпоинт `POST /api/internal/sessions/{session}/complete` (`CompleteVoiceSessionController` под `X-Internal-Secret`), fallback-обработка закрытия комнаты в `VoiceSessionLifecycle`, джоба `AnalyzeInterviewAssessment`, методы `DeepSeekCefrAssessor::assessInterview()` и `assessCalibration()`, а также очистка `raw_data.dialogue` в `PurgeTranscripts`.
  - Для быстрого старта и непрерывной калибровки добавлены миграции (`2026_12_02_000001`–`000003`), мутации `selectInitialLevel` и `dismissCalibrationNotice`, поля калибровки у `User`, `LevelCalibrator` (срабатывает в `AnalyzeVoiceSessionMistakes` после 3 завершённых `lesson`/`scenario` сессий с репликами ученика) и `RoadmapGenerator::recalibrate()` с сохранением пройденных уроков.
- **Agent (`agent/`):**
  - В `agent/prompts.py` добавлена сцена `ASSESSMENT_SCENE` (старт с ~A2 вопроса, адаптация A1–C1 за 3–5 ходов, запрет исправлений, маркер `[ASSESSMENT_COMPLETE]` с вырезанием до TTS в `strip_markdown_for_tts` / `strip_markdown_stream`).
  - В `agent/backend.py` и `agent/session.py` добавлены `report_session_complete()` и `AssessmentSessionController` (лимит 150 с, учёт ходов и транскрипта, отчёт при завершении или раннем отключении).
- **Frontend (`frontend/`):**
  - На `/level` основным путём стало 2-минутное голосовое интервью через `ConversationStage` + `useConversation` (`{ assessment: true }`) с подпиской `assessmentReady` и защитой `checkNow()` от устаревшего `previousAssessmentId`; добавлен быстрый старт (`A1`–`C1` или пропуск), а 1-минутная запись монолога оставлена как fallback.
  - На `/` добавлены прогресс-бейдж калибровки и закрываемое уведомление о смене уровня; вся японская копия вынесена в `frontend/app/constants/strings.ts`, `frontend/app/types/graphql.ts` обновлён через `codegen`.
- **Docker (`docker compose --profile full`):** пересобраны образы `api`, `web` и `voice-agent`, пересозданы и работают все 10 сервисов (`Up (healthy)`), в `coach_api` применены все 26 миграций и сброшен кэш Lighthouse.

## Проверено

- **Backend:**
  - `cd backend && ./vendor/bin/pint --test` — passed.
  - `cd backend && php artisan migrate:fresh --env=testing --force` (26 миграций) — passed.
  - `CodegenEnumsTest.php` (1/1, 47 assertions) + `VoiceInterviewAndCalibrationTest.php` (5/6, 48 assertions; единственный сбой на хосте — PHP 8.6.0 `E_DEPRECATED` в `ArraySessionHandler::validateId()`, в контейнере `coach_api` dev-зависимости не ставятся из-за `--no-dev`).
- **Agent:**
  - `cd agent && python3 -m unittest discover -s . -p "test_*.py"` — `Ran 139 tests — OK (skipped=16)` (без `livekit-agents` на хосте).
  - Все 26 `test_*` функций в `agent/test_prompts.py` — passed.
- **Frontend:**
  - `cd frontend && npm run codegen`, `npm run typecheck` и `npm run build` — passed.
- **Docker:**
  - `docker compose --profile full build api web voice-agent` и `up -d` — все 10 контейнеров `healthy`, `migrate:status` подтверждает 26/26 `Ran`, `lighthouse:clear-cache` выполнен.

## Дальше

1. Проверить живой пользовательский сценарий `/level` (интервью с LiveKit-агентом и быстрый старт) и авто-калибровку на `/` против локального `docker compose --profile full`.
2. Дождаться прогона CI (`ci.yml`) на PHP 8.4/8.5 + `phpredis` для подтверждения полного `php artisan test --compact`.

## Открытые вопросы

- Не проверялись вживую внешний Stripe checkout, Resend и раскатка Terraform на реальном AWS-аккаунте.

## Блокировано

Ничего.

## Прошлая сессия

- 2026-11-20 — `review-packages-1-4`: закрыты 4 пакета правки по код-ревью (биллинг/paywall, стабильность и безопасность бэкенда, агент и фронтенд WebRTC/Закон #4, Docker/Terraform/CI).
- 2026-11-18 — голос восстановлен: Deepgram Aura вместо Cartesia, free-план 30 минут/мес, телеметрия TTS.
- 2026-11-17 — подтверждение email, сброс пароля, Resend.
