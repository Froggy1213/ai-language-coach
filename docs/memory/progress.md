# Progress

Updated: 2026-12-18 · session: mobile-frontend-and-ec2-cicd — мобильный UI доработан на всех экранах, а CD переведён с ECS Fargate на живой однохостовый EC2 через AWS OIDC + SSM

## Сейчас

В production (`ap-northeast-1`, AWS Account `890942158228`, профиль `adilet.iusupov`):

- **Хост и сеть:** EC2 `i-012504df015e69d4a` (`kirie-prod-ec2`, `t4g.large`, Ubuntu 24.04 ARM64, 30 GB encrypted `gp3`, IMDSv2 `HttpTokens=required` + `HttpPutResponseHopLimit=2`), Elastic IP `175.41.194.202` (`eipalloc-098c71f78251200af`), изолированная VPC `vpc-0a7523ef6aaa09982` (`10.120.0.0/16`), подсеть `subnet-061db1d1d17ea03dd`, SG `sg-0284176dc2d89313d` (`80/tcp`, `443/tcp+udp`, `7881/tcp`, `7882/udp`, без порта `22` — управление через SSM).
- **Хранилище и IAM:** S3-бакет `kirieai-storage-890942158228` (Public Access Block, AES256, `EnforceTLSRequestsOnly`, CORS для `https://kirieai.xyz`, lifecycle 7 дней для `assessments/`), EC2-роль `kirie-prod-ec2-role` + `kirie-prod-ec2-profile`, а также CI/CD OIDC-провайдер `token.actions.githubusercontent.com` и роль `kirie-github-actions-ec2-cd` (`arn:aws:iam::890942158228:role/kirie-github-actions-ec2-cd`) с inline-политикой `kirie-ec2-ssm-deploy` (`ssm:SendCommand` только на `i-012504df015e69d4a` и `AWS-RunShellScript`, `ssm:GetCommandInvocation`, `ssm:ListCommandInvocations`, `ec2:DescribeInstances`; `sub` зафиксирован на `repo:Froggy1213/ai-language-coach:ref:refs/heads/main`).
- **Стек в `/opt/kirie` (`https://kirieai.xyz` + co-hosted `https://livekit.kirieai.xyz`):** все 10 сервисов (`api`, `horizon`, `reverb`, `scheduler`, `web`, `proxy`, `mysql`, `redis`, `livekit`, `voice-agent`) работают на коммите `928f8de`.
- **Локальные коммиты на `main` (готовы к push в `origin/main`):**
  - `a321156` — мобильная доработка оболочки, `viewport-fit=cover`, единого `TabBar`, `main.css`, лендинга (`LandingScrollytelling` и секций), экрана «今日» и auth/legal страниц;
  - `9b52259` — мобильная доработка `/roadmap` (`RoadmapGraph`, `RoadmapLesson`), `/lesson/*`, `/talk/*`, `ConversationStage`/`ConversationOrb`, `VoiceConsentGate` (`<dialog>`) и `CustomScenarioBuilder`;
  - `4a861e6` — мобильная доработка `/level` (`PronunciationPanel`), `/review` (сетка SM-2 2x2 на телефонах), `/reflect/*` (`MistakeItem`) и `/settings/*`;
  - `5195ca7` — перевод `cd.yml` и `scripts/deploy-ec2.sh` на EC2 OIDC + SSM, `continue-on-error: true` на `composer audit` / `npm audit` в `ci.yml`, `--skip-turn` + проверка `POST /graphql` в `scripts/smoke-test.sh`, синхронизация `docker/Caddyfile` (`{$LIVEKIT_DOMAIN}`) и `docs/deployment.md`.

## Проверено

- **Фронтенд на `main` (`5195ca7`):** `cd frontend && HOME=/tmp NUXT_TELEMETRY_DISABLED=1 npm run typecheck` PASS (`1991ms`), `npm run build` PASS (`1.87 MB`, `457 kB` gzip).
- **Playwright Chromium мобильный аудит (независимая проверка `verifier`, с моками GraphQL/CSRF на локальном built Nitro):** `132/132` проверок PASS (`0` ошибок) на `375x812`, `360x800` и `375x667` в тёмной и светлой темах (0 горизонтального скролла, таргеты >=44px, поля ввода >=16px, проверка Law #4 без хардкода японских строк в `.vue`, сохранность `THEME_BOOTSTRAP_SCRIPT_HASH` и `viewport-fit=cover`).
- **CI/CD и AWS:** YAML (`ci.yml`, `cd.yml`) OK, `bash -n` (`scripts/deploy-ec2.sh`, `scripts/smoke-test.sh`) OK, IAM Access Analyzer (`validate-policy`) — `0` замечаний по trust и inline-политике, живой `./scripts/smoke-test.sh --app-url https://kirieai.xyz --livekit livekit.kirieai.xyz --skip-turn` — `ALL SMOKE CHECKS PASSED`.

## Дальше

1. Пройти `gh auth login -h github.com` и прописать в `Froggy1213/ai-language-coach` секрет `AWS_ROLE_TO_ASSUME` и переменные (`AWS_DEPLOY_ENABLED`, `AWS_REGION`, `EC2_INSTANCE_ID`, `APP_DOMAIN`, `LIVEKIT_HOST`).
2. Сделать `git push origin main` и проверить первый автоматический прогон `CI` → `CD` на `https://kirieai.xyz`.
3. Выполнить ручную сквозную проверку на мобильном устройстве и настроить регулярные бэкапы MySQL в S3 (`docs/deployment.md` §7).

## Блокировано

- `gh` CLI локально не авторизован (`HTTP 401: Bad credentials`, прошлый device-код `C5C6-C871` истёк до подтверждения), поэтому секрет и переменные в GitHub Actions ещё не записаны.
