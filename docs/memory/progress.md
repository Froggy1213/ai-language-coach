# Progress

Updated: 2026-12-17 · session: ec2-prod-deploy-kirieai-xyz — приложение развёрнуто в production на AWS EC2 (`ap-northeast-1`) по адресу `https://kirieai.xyz` с S3-бакетом и co-hosted LiveKit (`https://livekit.kirieai.xyz`)

## Сейчас

В production (`ap-northeast-1`, AWS Account `890942158228`, профиль `adilet.iusupov`):

- **Хост и сеть:** EC2 `i-012504df015e69d4a` (`kirie-prod-ec2`, `t4g.large`, Ubuntu 24.04 ARM64, 30 GB encrypted `gp3`, IMDSv2 `HttpTokens=required` + `HttpPutResponseHopLimit=2`), Elastic IP `175.41.194.202` (`eipalloc-098c71f78251200af`), изолированная VPC `vpc-0a7523ef6aaa09982` (`10.120.0.0/16`), подсеть `subnet-061db1d1d17ea03dd`, SG `sg-0284176dc2d89313d` (`80/tcp`, `443/tcp+udp`, `7881/tcp`, `7882/udp`, без порта `22` — управление через SSM).
- **Хранилище и IAM:** S3-бакет `kirieai-storage-890942158228` (Public Access Block, AES256, `EnforceTLSRequestsOnly`, CORS для `https://kirieai.xyz`, lifecycle 7 дней для `assessments/`), IAM-роль `kirie-prod-ec2-role` + `kirie-prod-ec2-profile` (`AmazonSSMManagedInstanceCore` + доступ только к бакету, без статических AWS access keys).
- **Коммиты в `main`:** `db12b57` (перевод асинхронного AI на OpenRouter по умолчанию, проброс `LIVEKIT_DOMAIN`/`STORAGE_DOMAIN` в `proxy`, выравнивание доков) и `22cfdda` (разрешение пустых `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY` в `docker-compose.prod.yml` для работы через EC2 Instance Profile).
- **Стек в `/opt/kirie`:** все 10 сервисов (`api`, `horizon`, `reverb`, `scheduler`, `web`, `proxy`, `mysql`, `redis`, `livekit`, `voice-agent`) подняты и `healthy`, миграции и `GrammarPointSeeder --force` выполнены, TLS-сертификаты Let's Encrypt получены для `kirieai.xyz` и `livekit.kirieai.xyz`.

## Проверено

- **Локальные гейты (до деплоя):** Backend `617 passed (3199 assertions)`, Pint PASS, GraphQL schema PASS; Frontend codegen/typecheck/build PASS; Agent `143 passed, 0 skipped` внутри `ai-language-coach-agent:verify`; `./scripts/verify-images.sh` PASS.
- **Живой production (`https://kirieai.xyz`):**
  - `GET https://kirieai.xyz/up` — OK
  - `GET https://kirieai.xyz/` — OK
  - `POST https://kirieai.xyz/graphql` (`{ __typename }`) — `{"data":{"__typename":"Query"}}`
  - `GET https://livekit.kirieai.xyz/` — OK (TLS + signaling)
  - S3 `headBucket(kirieai-storage-890942158228)` из `coach_api` через EC2 Instance Profile (IMDSv2) — `S3_IMDS_OK`
  - Все 10 контейнеров (`coach_api`, `coach_horizon`, `coach_livekit`, `coach_mysql`, `coach_proxy`, `coach_redis`, `coach_reverb`, `coach_scheduler`, `coach_voice_agent`, `coach_web`) — `healthy`.

## Дальше

1. Сделать ручную сквозную проверку в браузере на `https://kirieai.xyz`: регистрация → письмо подтверждения от `noreply@kirieai.xyz` (Resend) → голосовой ассессмент (проверка загрузки в S3 + Deepgram + OpenRouter) → голосовой урок/сценарий (LiveKit + Groq + Deepgram).
2. Настроить регулярные бэкапы MySQL (`mysqldump` по `docs/deployment.md` §7) в S3/вне хоста.
3. При необходимости поддержки клиентов за жёсткими корпоративными фаерволами (без UDP) — вынести LiveKit на отдельный узел с TURN/TLS `:5349` (`infra/livekit/`).

## Блокировано

- Нет.
