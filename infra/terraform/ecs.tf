# ECS Fargate Cluster, Task Definitions, and Services (Plan §0, §2, §5, §8)
#
# Constraints & Roles (Plan §8, README -> Production images):
# 1. laravel-app: default CMD (nginx + php-fpm on :8080) behind ALB.
# 2. horizon-worker: php artisan horizon (public subnet, no NAT).
# 3. reverb: php artisan reverb:start --host=0.0.0.0 --port=8081 (1 instance, behind ALB).
# 4. voice-agent-worker: Python livekit-agents worker (public subnet, no NAT, autoscaled).
# 5. web: Nuxt 4 Nitro frontend behind ALB.
#
# Configuration:
# Injected via Secrets Manager (valueFrom) rather than plaintext.
#
# stopTimeout is bounded by Fargate, not by this file. The documented maximum is
# 120 seconds (Amazon ECS "task definition parameters for Fargate" ->
# Container timeouts -> stopTimeout), and a larger value is rejected at
# register-task-definition. Every service here runs on FARGATE, so both the
# Horizon drain (was 360) and the voice-agent drain (was 420) were unreachable:
# the container was SIGKILLed two minutes in regardless. Both now sit at the cap,
# and the in-process drains are configured to finish *before* it, so the workers
# exit on their own terms instead of being killed.
# https://docs.aws.amazon.com/AmazonECS/latest/developerguide/task_definition_parameters.html

resource "aws_ecs_cluster" "main" {
  name = "${var.name_prefix}-cluster"

  setting {
    name  = "containerInsights"
    value = "enabled"
  }

  tags = {
    Name = "${var.name_prefix}-cluster"
  }
}

resource "aws_ecs_cluster_capacity_providers" "main" {
  cluster_name = aws_ecs_cluster.main.name

  capacity_providers = ["FARGATE", "FARGATE_SPOT"]

  default_capacity_provider_strategy {
    base              = 1
    weight            = 100
    capacity_provider = "FARGATE"
  }
}

# ------------------------------------------------------------------------------
# IAM Roles for ECS Tasks
# ------------------------------------------------------------------------------
resource "aws_iam_role" "ecs_execution_role" {
  name = "${var.name_prefix}-ecs-execution-role"

  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Action = "sts:AssumeRole"
        Effect = "Allow"
        Principal = {
          Service = "ecs-tasks.amazonaws.com"
        }
      }
    ]
  })
}

resource "aws_iam_role_policy_attachment" "ecs_execution_standard" {
  role       = aws_iam_role.ecs_execution_role.name
  policy_arn = "arn:aws:iam::aws:policy/service-role/AmazonECSTaskExecutionRolePolicy"
}

resource "aws_iam_role_policy_attachment" "ecs_execution_secrets" {
  role       = aws_iam_role.ecs_execution_role.name
  policy_arn = aws_iam_policy.ecs_secrets_access.arn
}

resource "aws_iam_role" "ecs_laravel_task_role" {
  name = "${var.name_prefix}-ecs-laravel-task-role"

  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Action = "sts:AssumeRole"
        Effect = "Allow"
        Principal = {
          Service = "ecs-tasks.amazonaws.com"
        }
      }
    ]
  })
}

# Minimal empty task role (no S3 or CloudWatch permissions) for services that
# require no AWS API access at runtime (web, reverb, voice-agent-worker).
resource "aws_iam_role" "ecs_minimal_task_role" {
  name = "${var.name_prefix}-ecs-minimal-task-role"

  assume_role_policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Action = "sts:AssumeRole"
        Effect = "Allow"
        Principal = {
          Service = "ecs-tasks.amazonaws.com"
        }
      }
    ]
  })
}

# Task role policy allowing S3 presigning, uploads, downloads, and deletions (Plan §5)
resource "aws_iam_policy" "ecs_task_s3_policy" {
  name        = "${var.name_prefix}-ecs-task-s3-policy"
  description = "Allows ECS tasks to interact with S3 assessment audio bucket"

  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect = "Allow"
        Action = [
          "s3:GetObject",
          "s3:PutObject",
          "s3:DeleteObject",
          "s3:AbortMultipartUpload"
        ]
        Resource = "${aws_s3_bucket.storage.arn}/*"
      },
      {
        Effect = "Allow"
        Action = [
          "s3:ListBucket"
        ]
        Resource = aws_s3_bucket.storage.arn
      }
    ]
  })
}

resource "aws_iam_role_policy_attachment" "ecs_task_s3" {
  role       = aws_iam_role.ecs_laravel_task_role.name
  policy_arn = aws_iam_policy.ecs_task_s3_policy.arn
}

# Task role policy allowing Laravel to publish custom voice telemetry metrics to CloudWatch
resource "aws_iam_policy" "ecs_task_cloudwatch_metrics" {
  name        = "${var.name_prefix}-ecs-task-cloudwatch-metrics-policy"
  description = "Allows ECS tasks to publish custom application metrics to CloudWatch"

  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect   = "Allow"
        Action   = ["cloudwatch:PutMetricData"]
        Resource = "*"
        Condition = {
          StringEquals = {
            "cloudwatch:namespace" = "AiLanguageCoach/Voice"
          }
        }
      }
    ]
  })
}

resource "aws_iam_role_policy_attachment" "ecs_task_cloudwatch_metrics" {
  role       = aws_iam_role.ecs_laravel_task_role.name
  policy_arn = aws_iam_policy.ecs_task_cloudwatch_metrics.arn
}

# ------------------------------------------------------------------------------
# Private Service Discovery (Cloud Map) for Internal Task-to-Task Communication
# ------------------------------------------------------------------------------
# Laravel and Horizon publish broadcast events to Reverb over HTTP on :8081
# (`/apps/<app_id>/events`), while the public ALB exposes only the browser
# WebSocket path `/app/*`. Cloud Map gives Reverb a stable private A record
# inside the VPC (`reverb.<name_prefix>.internal`).
resource "aws_service_discovery_private_dns_namespace" "internal" {
  name        = "${var.name_prefix}.internal"
  description = "Private DNS namespace for internal ECS service-to-service discovery"
  vpc         = aws_vpc.main.id
}

resource "aws_service_discovery_service" "reverb" {
  name = "reverb"

  dns_config {
    namespace_id = aws_service_discovery_private_dns_namespace.internal.id

    dns_records {
      ttl  = 10
      type = "A"
    }

    routing_policy = "MULTIVALUE"
  }

  health_check_custom_config {
    failure_threshold = 1
  }
}

# ------------------------------------------------------------------------------
# Common Environment & Secrets Helpers
# ------------------------------------------------------------------------------
locals {
  secret_arn = aws_secretsmanager_secret.app_secrets.arn

  laravel_common_env = [
    { name = "APP_NAME", value = "Kirie" },
    { name = "APP_ENV", value = var.environment },
    { name = "APP_DEBUG", value = "false" },
    { name = "LOG_CHANNEL", value = "stderr" },
    { name = "LOG_LEVEL", value = "info" },
    { name = "APP_URL", value = "https://${var.app_domain}" },
    { name = "FRONTEND_URL", value = "https://${var.app_domain}" },
    { name = "DB_CONNECTION", value = "mysql" },
    { name = "DB_HOST", value = aws_db_instance.main.address },
    { name = "DB_PORT", value = "3306" },
    { name = "DB_DATABASE", value = var.db_name },
    { name = "DB_USERNAME", value = var.db_username },
    { name = "MYSQL_ATTR_SSL_CA", value = "/etc/ssl/certs/rds-global-bundle.pem" },
    { name = "REDIS_SCHEME", value = "tls" },
    { name = "REDIS_HOST", value = aws_elasticache_replication_group.main.primary_endpoint_address },
    { name = "REDIS_PORT", value = "6379" },
    { name = "SESSION_DRIVER", value = "database" },
    # The SPA and the API share one origin: the ALB routes /graphql*, /api/*,
    # /sanctum/* and /up to Laravel and everything else to Nuxt on the same
    # hostname. SESSION_DOMAIN therefore stays unset, which keeps the session
    # cookie host-only instead of opening it to every subdomain. Secure is safe
    # because the ALB terminates TLS and redirects http to https.
    { name = "SESSION_SECURE_COOKIE", value = "true" },
    { name = "CACHE_STORE", value = "redis" },
    { name = "QUEUE_CONNECTION", value = "redis" },
    { name = "BROADCAST_CONNECTION", value = "reverb" },
    { name = "LIGHTHOUSE_BROADCASTER", value = "reverb" },
    { name = "LIGHTHOUSE_SUBSCRIPTION_STORAGE", value = "redis" },
    # Every opened subscription is a key in ElastiCache, and it is removed when
    # the client unsubscribes, the result is pushed, or this TTL expires. A
    # learner who closes the tab unsubscribes from nothing, so without the TTL
    # those keys are never reclaimed. Matches the local default (backend/.env).
    { name = "LIGHTHOUSE_SUBSCRIPTION_STORAGE_TTL", value = "3600" },
    { name = "LIGHTHOUSE_QUERY_CACHE_ENABLE", value = "false" },
    { name = "LIGHTHOUSE_QUERY_CACHE_MODE", value = "opcache" },
    { name = "LIGHTHOUSE_MAX_QUERY_DEPTH", value = "10" },
    { name = "LIGHTHOUSE_MAX_QUERY_COMPLEXITY", value = "50" },
    # Internal task-to-task target for publishing Pusher/Reverb events (`/apps/*`).
    # Resolved inside the VPC via AWS Cloud Map; the browser connects through the
    # public ALB on wss://<app_domain>/app/<key> (configured on the web service).
    { name = "REVERB_HOST", value = "reverb.${aws_service_discovery_private_dns_namespace.internal.name}" },
    { name = "REVERB_PORT", value = "8081" },
    { name = "REVERB_SCHEME", value = "http" },
    { name = "CORS_ALLOWED_ORIGINS", value = "https://${var.app_domain}" },
    { name = "TRUSTED_PROXIES", value = var.vpc_cidr },
    { name = "SANCTUM_STATEFUL_DOMAINS", value = "${var.app_domain},www.${var.app_domain}" },
    { name = "AWS_DEFAULT_REGION", value = var.aws_region },
    { name = "AWS_BUCKET", value = aws_s3_bucket.storage.bucket },
    { name = "AWS_USE_PATH_STYLE_ENDPOINT", value = "false" },
    # Application-level CloudWatch metrics (App\Observability\CloudWatchMetricPublisher).
    { name = "CLOUDWATCH_METRICS_ENABLED", value = var.cloudwatch_metrics_enabled ? "true" : "false" },
    { name = "CLOUDWATCH_METRICS_NAMESPACE", value = "AiLanguageCoach/Voice" },
    { name = "CLOUDWATCH_METRICS_REGION", value = var.aws_region },
    { name = "CLOUDWATCH_METRICS_ENVIRONMENT", value = var.environment },
    # Internal LiveKit communication dials the private IP inside the VPC so
    # Twirp admin bearer tokens never traverse the public internet.
    # Public browser connections use LIVEKIT_PUBLIC_URL (wss://<livekit_domain>),
    # where Caddy on the LiveKit node terminates TLS on :443.
    { name = "LIVEKIT_URL", value = "ws://${aws_instance.livekit.private_ip}:7880" },
    { name = "LIVEKIT_PUBLIC_URL", value = "wss://${var.livekit_domain}" },
    { name = "LIVEKIT_SERVER_TOKEN_TTL_SECONDS", value = "60" },
    { name = "VOICE_AGENT_NAME", value = "ai-language-coach" },
    # Batch STT for the onboarding assessment. The `dij-digital/deepgram-laravel`
    # package reads this key for its own default model, whose fallback is still
    # Nova-2 — the previous generation, and a different model from the Nova-3 the
    # streaming agent uses. Named once here so both passes transcribe the same way.
    { name = "DEEPGRAM_DEFAULT_MODEL", value = "nova-3" },
    # Transactional email (email verification, password reset) via Resend.
    { name = "MAIL_MAILER", value = var.mail_mailer },
    { name = "MAIL_FROM_ADDRESS", value = var.mail_from_address != "" ? var.mail_from_address : "noreply@${var.app_domain}" },
    { name = "MAIL_FROM_NAME", value = "Kirie" }
  ]

  # Non-mail Laravel environment for DB-only roles (scheduler, migration) that do
  # not send transactional emails and therefore must not receive RESEND_API_KEY.
  laravel_no_mail_env = [
    for e in local.laravel_common_env : (
      e.name == "MAIL_MAILER" ? { name = "MAIL_MAILER", value = "log" } : e
    )
  ]

  # Scoped environment for Reverb (WebSocket server only: no DB, S3, Stripe,
  # LiveKit, or mail credentials). SESSION_SECURE_COOKIE and CORS_ALLOWED_ORIGINS
  # satisfy ProductionSanityCheck on boot.
  reverb_env = [
    { name = "APP_NAME", value = "Kirie" },
    { name = "APP_ENV", value = var.environment },
    { name = "APP_DEBUG", value = "false" },
    { name = "LOG_CHANNEL", value = "stderr" },
    { name = "LOG_LEVEL", value = "info" },
    { name = "SESSION_SECURE_COOKIE", value = "true" },
    { name = "CORS_ALLOWED_ORIGINS", value = "https://${var.app_domain}" },
    { name = "REVERB_ALLOWED_ORIGINS", value = "https://${var.app_domain}" },
    { name = "REDIS_SCHEME", value = "tls" },
    { name = "REDIS_HOST", value = aws_elasticache_replication_group.main.primary_endpoint_address },
    { name = "REDIS_PORT", value = "6379" },
    { name = "BROADCAST_CONNECTION", value = "reverb" },
    { name = "REVERB_HOST", value = "reverb.${aws_service_discovery_private_dns_namespace.internal.name}" },
    { name = "REVERB_PORT", value = "8081" },
    { name = "REVERB_SCHEME", value = "http" }
  ]

  laravel_app_secret_keys = [
    "APP_KEY",
    "DB_PASSWORD",
    "REDIS_PASSWORD",
    "REVERB_APP_ID",
    "REVERB_APP_KEY",
    "REVERB_APP_SECRET",
    "LIVEKIT_API_KEY",
    "LIVEKIT_API_SECRET",
    "VOICE_INTERNAL_SECRET",
    "DEEPGRAM_API_KEY",
    "DEEPSEEK_API_KEY",
    "RESEND_API_KEY",
    "SENTRY_DSN",
    "STRIPE_SECRET",
    "STRIPE_WEBHOOK_SECRET",
    "STRIPE_PRICE_ENTRY_MONTHLY",
    "STRIPE_PRICE_ENTRY_YEARLY",
    "STRIPE_PRICE_STANDARD_MONTHLY",
    "STRIPE_PRICE_STANDARD_YEARLY",
    "STRIPE_PRICE_PRO_MONTHLY",
    "STRIPE_PRICE_PRO_YEARLY"
  ]

  laravel_app_secrets = [
    for k in local.laravel_app_secret_keys : {
      name      = k
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  horizon_secret_keys = [
    "APP_KEY",
    "DB_PASSWORD",
    "REDIS_PASSWORD",
    "REVERB_APP_ID",
    "REVERB_APP_KEY",
    "REVERB_APP_SECRET",
    "DEEPGRAM_API_KEY",
    "DEEPSEEK_API_KEY",
    "RESEND_API_KEY",
    "SENTRY_DSN"
  ]

  horizon_secrets = [
    for k in local.horizon_secret_keys : {
      name      = k
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  reverb_secret_keys = [
    "REDIS_PASSWORD",
    "REVERB_APP_ID",
    "REVERB_APP_KEY",
    "REVERB_APP_SECRET",
    "SENTRY_DSN"
  ]

  reverb_secrets = [
    for k in local.reverb_secret_keys : {
      name      = k
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  db_worker_secret_keys = [
    "APP_KEY",
    "DB_PASSWORD",
    "REDIS_PASSWORD",
    "SENTRY_DSN"
  ]

  db_worker_secrets = [
    for k in local.db_worker_secret_keys : {
      name      = k
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  voice_agent_secret_keys = [
    "LIVEKIT_API_KEY",
    "LIVEKIT_API_SECRET",
    "VOICE_INTERNAL_SECRET",
    "DEEPGRAM_API_KEY",
    "DEEPSEEK_API_KEY",
    "GROQ_API_KEY",
    "CEREBRAS_API_KEY",
    "CARTESIA_API_KEY",
    "OPENAI_API_KEY",
    "SENTRY_DSN"
  ]

  voice_agent_secrets = [
    for k in local.voice_agent_secret_keys : {
      name      = k
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  web_secrets = [
    for k in ["REVERB_APP_KEY"] : {
      name      = "NUXT_PUBLIC_${k}"
      valueFrom = "${local.secret_arn}:${k}::"
    }
  ]

  log_configs = {
    for svc, lg in aws_cloudwatch_log_group.services : svc => {
      logDriver = "awslogs"
      options = {
        "awslogs-group"         = lg.name
        "awslogs-region"        = var.aws_region
        "awslogs-stream-prefix" = "ecs"
      }
    }
  }
}

# ------------------------------------------------------------------------------
# 1. Service: laravel-app (Plan §2, §8)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "laravel_app" {
  family                   = "${var.name_prefix}-laravel-app"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_laravel_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "api"
      image       = "${aws_ecr_repository.repos["api"].repository_url}:${var.image_tag}"
      essential   = true
      user        = "www-data"
      stopTimeout = 60
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      portMappings = [
        {
          containerPort = 8080
          protocol      = "tcp"
        }
      ]
      environment = local.laravel_common_env
      secrets     = local.laravel_app_secrets
      healthCheck = {
        command     = ["CMD-SHELL", "wget -q -O /dev/null http://127.0.0.1:8080/up || exit 1"]
        interval    = 15
        timeout     = 5
        retries     = 3
        startPeriod = 20
      }
      logConfiguration = local.log_configs["laravel-app"]
    }
  ])
}

resource "aws_ecs_service" "laravel_app" {
  name            = "laravel-app"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.laravel_app.arn
  desired_count   = 2
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.laravel_app.id]
    assign_public_ip = true # Plan §0, §8: Public subnet, no NAT
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.laravel_app.arn
    container_name   = "api"
    container_port   = 8080
  }

  depends_on = [aws_lb_listener.https]
}

# ------------------------------------------------------------------------------
# 2. Service: horizon-worker (Plan §0, §5, §8)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "horizon_worker" {
  family                   = "${var.name_prefix}-horizon-worker"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_laravel_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "horizon"
      image       = "${aws_ecr_repository.repos["api"].repository_url}:${var.image_tag}"
      essential   = true
      user        = "www-data"
      command     = ["php", "artisan", "horizon"]
      stopTimeout = 120 # Fargate caps stopTimeout at 120s; the 300s job timeout cannot be drained on this launch type, so an in-flight job is retried instead (see the note at the top of this file)
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      environment = local.laravel_common_env
      secrets     = local.horizon_secrets
      healthCheck = {
        command     = ["CMD-SHELL", "php artisan horizon:status || exit 1"]
        interval    = 30
        timeout     = 5
        retries     = 3
        startPeriod = 20
      }
      logConfiguration = local.log_configs["horizon-worker"]
    }
  ])
}

resource "aws_ecs_service" "horizon_worker" {
  name            = "horizon-worker"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.horizon_worker.arn
  desired_count   = 1
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.horizon_worker.id]
    assign_public_ip = true # Plan §0, §8: Public subnet, no NAT
  }
}

# ------------------------------------------------------------------------------
# 3. Service: reverb (Plan §2, §5, §8)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "reverb" {
  family                   = "${var.name_prefix}-reverb"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "256"
  memory                   = "512"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_minimal_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "reverb"
      image       = "${aws_ecr_repository.repos["api"].repository_url}:${var.image_tag}"
      essential   = true
      user        = "www-data"
      command     = ["php", "artisan", "reverb:start", "--host=0.0.0.0", "--port=8081"]
      stopTimeout = 60
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      portMappings = [
        {
          containerPort = 8081
          protocol      = "tcp"
        }
      ]
      environment = local.reverb_env
      secrets     = local.reverb_secrets
      healthCheck = {
        # Decision 34: Probe socket on port 8081 (wget / fails because root is 404)
        command     = ["CMD-SHELL", "php -r 'exit(@fsockopen(\"127.0.0.1\", 8081) ? 0 : 1);'"]
        interval    = 30
        timeout     = 5
        retries     = 3
        startPeriod = 10
      }
      logConfiguration = local.log_configs["reverb"]
    }
  ])
}

resource "aws_ecs_service" "reverb" {
  name            = "reverb"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.reverb.arn
  desired_count   = 1 # Plan §0, §8: Exactly 1 instance in V1
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.reverb.id]
    assign_public_ip = true # Plan §0, §8: Public subnet, no NAT
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.reverb.arn
    container_name   = "reverb"
    container_port   = 8081
  }

  service_registries {
    registry_arn = aws_service_discovery_service.reverb.arn
  }

  depends_on = [aws_lb_listener.https]
}

# ------------------------------------------------------------------------------
# 3b. Service: scheduler (Laravel Schedule Worker for Daily Privacy Purges)
# ------------------------------------------------------------------------------
# Runs `php artisan schedule:work` continuously so daily retention purges
# (`privacy:purge-transcripts`, `privacy:purge-orphan-audio`) in
# `backend/routes/console.php` execute reliably without Fargate cold-start
# minute-boundary misses.
resource "aws_ecs_task_definition" "scheduler" {
  family                   = "${var.name_prefix}-scheduler"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "256"
  memory                   = "512"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_laravel_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "scheduler"
      image       = "${aws_ecr_repository.repos["api"].repository_url}:${var.image_tag}"
      essential   = true
      user        = "www-data"
      command     = ["php", "artisan", "schedule:work"]
      stopTimeout = 60
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      environment = local.laravel_no_mail_env
      secrets     = local.db_worker_secrets
      healthCheck = {
        command     = ["CMD-SHELL", "pgrep -f 'artisan schedule:work' > /dev/null || exit 1"]
        interval    = 30
        timeout     = 5
        retries     = 3
        startPeriod = 10
      }
      logConfiguration = local.log_configs["scheduler"]
    }
  ])
}

resource "aws_ecs_service" "scheduler" {
  name                               = "scheduler"
  cluster                            = aws_ecs_cluster.main.id
  task_definition                    = aws_ecs_task_definition.scheduler.arn
  desired_count                      = 1
  launch_type                        = "FARGATE"
  deployment_minimum_healthy_percent = 0
  deployment_maximum_percent         = 100

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.horizon_worker.id]
    assign_public_ip = true # Plan §0, §8: Public subnet, no NAT
  }
}

# ------------------------------------------------------------------------------
# 4. Service: voice-agent-worker (Plan §0, §2, §5, §7, §8)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "voice_agent_worker" {
  family                   = "${var.name_prefix}-voice-agent-worker"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "1024"
  memory                   = "2048"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_minimal_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "voice-agent"
      image       = "${aws_ecr_repository.repos["agent"].repository_url}:${var.image_tag}"
      essential   = true
      command     = ["python", "agent.py", "start"]
      stopTimeout = var.voice_agent_stop_timeout # Fargate cap; DRAIN_TIMEOUT_SECONDS is set below it so the worker exits before the SIGKILL
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      portMappings = [
        {
          containerPort = 8081
          protocol      = "tcp"
        }
      ]
      environment = [
        # Internal LiveKit endpoint inside VPC — see livekit-tls hardening.
        { name = "APP_ENV", value = var.environment },
        { name = "SENTRY_ENVIRONMENT", value = var.environment },
        { name = "LIVEKIT_URL", value = "ws://${aws_instance.livekit.private_ip}:7880" },
        { name = "VOICE_AGENT_NAME", value = "ai-language-coach" },
        { name = "BACKEND_INTERNAL_URL", value = "https://${var.app_domain}" },
        # The dialogue model is a decision recorded here, not something inferred
        # from whichever API key happens to be in the environment: plan §7 asks
        # for the benchmark to choose it, and auto-detection chose the one
        # provider the benchmark had disqualified.
        { name = "LLM_PROVIDER", value = var.voice_agent_llm_provider },
        { name = "LLM_MODEL", value = var.voice_agent_llm_model },
        { name = "LLM_BASE_URL", value = var.voice_agent_llm_base_url },
        { name = "ALLOW_SLOW_DIALOGUE_LLM", value = var.voice_agent_allow_slow_llm ? "true" : "false" },
        # Recognition and synthesis. The language comes from the job metadata;
        # the model is pinned so a plugin upgrade cannot change it silently.
        { name = "DEEPGRAM_STT_MODEL", value = "nova-3" },
        # Turn handling: the end-of-utterance model ships inside the
        # livekit-local-inference wheel (on-device, no LiveKit Cloud call), and
        # `dynamic` lets it stretch the silence window mid-sentence instead of
        # always committing after a fixed wait.
        { name = "TURN_DETECTION", value = var.voice_agent_turn_detection ? "true" : "false" },
        { name = "ENDPOINTING_MODE", value = var.voice_agent_endpointing_mode },
        { name = "ENDPOINTING_MIN_DELAY_SECONDS", value = tostring(var.voice_agent_endpointing_min_delay) },
        { name = "ENDPOINTING_MAX_DELAY_SECONDS", value = tostring(var.voice_agent_endpointing_max_delay) },
        { name = "PREEMPTIVE_GENERATION", value = var.voice_agent_preemptive_generation ? "true" : "false" },
        # Plan §5, §7: the worker pool, as measured by load/dispatch_capacity.py.
        # livekit-agents 1.8.5 has no max_processes field — the ceiling is
        # load_threshold plus this task's CPU — so there is no MAX_PROCESSES here.
        { name = "NUM_IDLE_PROCESSES", value = tostring(var.voice_agent_num_idle_processes) },
        { name = "LOAD_THRESHOLD", value = tostring(var.voice_agent_load_threshold) },
        { name = "DRAIN_TIMEOUT_SECONDS", value = tostring(var.voice_agent_drain_timeout) }
      ]
      secrets = local.voice_agent_secrets
      healthCheck = {
        # Agent worker exposes health on :8081 once registered with LiveKit
        command     = ["CMD-SHELL", "curl -fsS -o /dev/null http://127.0.0.1:8081/ || exit 1"]
        interval    = 15
        timeout     = 5
        retries     = 5
        startPeriod = 25
      }
      logConfiguration = local.log_configs["voice-agent-worker"]
    }
  ])
}

resource "aws_ecs_service" "voice_agent_worker" {
  name            = "voice-agent-worker"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.voice_agent_worker.arn
  desired_count   = var.voice_agent_min_capacity
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.voice_agent_worker.id]
    assign_public_ip = true # Plan §0, §8: Public subnet, no NAT
  }

  lifecycle {
    ignore_changes = [desired_count]
  }
}

# ------------------------------------------------------------------------------
# Voice Agent Autoscaling (Second line of defence — Plan §5, §7)
# ------------------------------------------------------------------------------
resource "aws_appautoscaling_target" "voice_agent" {
  max_capacity       = var.voice_agent_max_capacity
  min_capacity       = var.voice_agent_min_capacity
  resource_id        = "service/${aws_ecs_cluster.main.name}/${aws_ecs_service.voice_agent_worker.name}"
  scalable_dimension = "ecs:service:DesiredCount"
  service_namespace  = "ecs"
}

resource "aws_appautoscaling_policy" "voice_agent_cpu" {
  name               = "${var.name_prefix}-voice-agent-cpu-scaling"
  policy_type        = "TargetTrackingScaling"
  resource_id        = aws_appautoscaling_target.voice_agent.resource_id
  scalable_dimension = aws_appautoscaling_target.voice_agent.scalable_dimension
  service_namespace  = aws_appautoscaling_target.voice_agent.service_namespace

  target_tracking_scaling_policy_configuration {
    predefined_metric_specification {
      predefined_metric_type = "ECSServiceAverageCPUUtilization"
    }
    target_value       = 70.0
    scale_in_cooldown  = 300
    scale_out_cooldown = 60
  }
}

# ------------------------------------------------------------------------------
# 5. Service: web (Nuxt 4 Nitro Frontend — Plan §2, §8)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "web" {
  family                   = "${var.name_prefix}-web"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "256"
  memory                   = "512"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_minimal_task_role.arn

  container_definitions = jsonencode([
    {
      name      = "web"
      image     = "${aws_ecr_repository.repos["web"].repository_url}:${var.image_tag}"
      essential = true
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      portMappings = [
        {
          containerPort = 3000
          protocol      = "tcp"
        }
      ]
      environment = [
        { name = "NODE_ENV", value = "production" },
        { name = "NITRO_PORT", value = "3000" },
        { name = "NITRO_HOST", value = "0.0.0.0" },
        { name = "NUXT_PUBLIC_BACKEND_URL", value = "https://${var.app_domain}" },
        { name = "NUXT_PUBLIC_REVERB_HOST", value = var.app_domain },
        { name = "NUXT_PUBLIC_REVERB_PORT", value = "443" },
        { name = "NUXT_PUBLIC_REVERB_SCHEME", value = "https" },
        { name = "NUXT_PUBLIC_LEGAL_OPERATOR_NAME", value = var.legal_operator_name },
        { name = "NUXT_PUBLIC_LEGAL_ADDRESS", value = var.legal_address },
        { name = "NUXT_PUBLIC_LEGAL_PHONE", value = var.legal_phone },
        { name = "NUXT_PUBLIC_LEGAL_EMAIL", value = var.legal_email }
      ]
      secrets = local.web_secrets
      healthCheck = {
        command     = ["CMD-SHELL", "wget -q -O /dev/null http://127.0.0.1:3000/ || exit 1"]
        interval    = 30
        timeout     = 5
        retries     = 3
        startPeriod = 15
      }
      logConfiguration = local.log_configs["web"]
    }
  ])
}

resource "aws_ecs_service" "web" {
  name            = "web"
  cluster         = aws_ecs_cluster.main.id
  task_definition = aws_ecs_task_definition.web.arn
  desired_count   = 2
  launch_type     = "FARGATE"

  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.web.id]
    assign_public_ip = true
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.web.arn
    container_name   = "web"
    container_port   = 3000
  }

  depends_on = [aws_lb_listener.https]
}

# ------------------------------------------------------------------------------
# 6. One-off Task Definition: Database Migrations (Plan §8, CD Workflow)
# ------------------------------------------------------------------------------
resource "aws_ecs_task_definition" "migration" {
  family                   = "${var.name_prefix}-migration"
  network_mode             = "awsvpc"
  requires_compatibilities = ["FARGATE"]
  cpu                      = "256"
  memory                   = "512"
  execution_role_arn       = aws_iam_role.ecs_execution_role.arn
  task_role_arn            = aws_iam_role.ecs_laravel_task_role.arn

  container_definitions = jsonencode([
    {
      name        = "migration"
      image       = "${aws_ecr_repository.repos["api"].repository_url}:${var.image_tag}"
      essential   = true
      user        = "www-data"
      command     = ["php", "artisan", "migrate", "--force"]
      linuxParameters = {
        capabilities = {
          drop = ["ALL"]
        }
      }
      environment      = local.laravel_no_mail_env
      secrets          = local.db_worker_secrets
      logConfiguration = local.log_configs["laravel-app"]
    }
  ])
}
