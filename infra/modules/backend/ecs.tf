resource "random_bytes" "app_key" {
  length = 32

  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_ssm_parameter" "app_key" {
  name  = "/${var.ssm_prefix}/APP_KEY"
  type  = "SecureString"
  value = "base64:${random_bytes.app_key.base64}"

  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_ecr_repository" "api" {
  name                 = "${var.name}-api"
  image_tag_mutability = "IMMUTABLE"
  image_scanning_configuration {
    scan_on_push = true
  }
}

resource "aws_ecr_lifecycle_policy" "api" {
  repository = aws_ecr_repository.api.name
  policy = jsonencode({
    rules = [{
      rulePriority = 1
      description  = "Keep the last 20 images"
      selection    = { tagStatus = "any", countType = "imageCountMoreThan", countNumber = 20 }
      action       = { type = "expire" }
    }]
  })
}

resource "aws_cloudwatch_log_group" "api" {
  name              = "/${var.ssm_prefix}/api"
  retention_in_days = var.log_retention_days
}

resource "aws_ecs_cluster" "this" {
  name = var.name
  setting {
    name  = "containerInsights"
    value = "disabled"
  }
}

locals {
  environment = [for k, v in {
    APP_NAME                    = "Aula+"
    APP_ENV                     = "production"
    APP_DEBUG                   = "false"
    APP_URL                     = "https://${var.api_domain}"
    FRONTEND_URL                = "https://${var.app_domain}"
    APP_LOCALE                  = "es"
    APP_FALLBACK_LOCALE         = "en"
    SCHOOL_TIMEZONE             = "America/Montevideo"
    TRUSTED_PROXIES             = var.vpc_cidr
    SANCTUM_STATEFUL_DOMAINS    = var.app_domain
    SESSION_DRIVER              = "database"
    SESSION_DOMAIN              = var.cookie_domain
    SESSION_SECURE_COOKIE       = "true"
    CACHE_STORE                 = "database"
    QUEUE_CONNECTION            = "database"
    LOG_CHANNEL                 = "stderr"
    LOG_LEVEL                   = "info"
    DB_CONNECTION               = "pgsql"
    DB_HOST                     = var.db.host
    DB_PORT                     = tostring(var.db.port)
    DB_DATABASE                 = var.db.name
    DB_USERNAME                 = var.db.username
    DB_SSLMODE                  = "require"
    AWS_DEFAULT_REGION          = local.region
    AWS_BUCKET                  = var.files_bucket.name
    AWS_USE_PATH_STYLE_ENDPOINT = "false"
    SYLLABUS_DISK               = "s3"
    REPORT_DISK                 = "s3"
    MATERIAL_DISK               = "s3"
    MAIL_MAILER                 = "ses"
    MAIL_FROM_ADDRESS           = var.mail_from_address
    MAIL_FROM_NAME              = "Aula+"
    SUPPORT_NOTIFY_EMAILS       = var.support_notify_emails
    AI_PROVIDER                 = "bedrock"
    BEDROCK_AUTH                = "iam"
    BEDROCK_REGION              = local.region
    BEDROCK_MODEL               = var.bedrock_model
  } : { name = k, value = v }]

  secrets = [
    { name = "APP_KEY", valueFrom = aws_ssm_parameter.app_key.arn },
    { name = "DB_PASSWORD", valueFrom = var.db.password_parameter_arn },
  ]

  container_base = {
    image       = "${aws_ecr_repository.api.repository_url}:${var.image_tag}"
    essential   = true
    environment = local.environment
    secrets     = local.secrets
  }

  restart_in_place = { enabled = true, restartAttemptPeriod = 60 }

  log_options = {
    "awslogs-group"  = aws_cloudwatch_log_group.api.name
    "awslogs-region" = local.region
  }
}

resource "aws_ecs_task_definition" "web" {
  family                   = "${var.name}-web"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  container_definitions = jsonencode([merge(local.container_base, {
    name             = "web"
    portMappings     = [{ containerPort = 8080, protocol = "tcp" }]
    logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "web" }) }
  })])
}

# One task, two containers: the queue worker and the only scheduler.
resource "aws_ecs_task_definition" "worker" {
  family                   = "${var.name}-worker"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  # queue:work exits on purpose (--max-time, --memory). Both containers are
  # essential, so without an in-place restart that exit would stop the whole
  # task, scheduler included, every hour: a gap that could land on the daily
  # alerts' minute and skip them. The restart policy restarts just that
  # container; a crash within restartAttemptPeriod still stops the task.
  container_definitions = jsonencode([
    merge(local.container_base, {
      name             = "queue"
      command          = ["php", "/var/www/html/artisan", "queue:work", "--sleep=3", "--max-time=3600"]
      stopTimeout      = 120
      restartPolicy    = local.restart_in_place
      logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "queue" }) }
    }),
    merge(local.container_base, {
      name             = "scheduler"
      command          = ["php", "/var/www/html/artisan", "schedule:work"]
      stopTimeout      = 30
      restartPolicy    = local.restart_in_place
      logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "scheduler" }) }
    }),
  ])
}

# Run once per deploy by CI (no service).
resource "aws_ecs_task_definition" "migrate" {
  family                   = "${var.name}-migrate"
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = "512"
  memory                   = "1024"
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "ARM64"
  }

  container_definitions = jsonencode([merge(local.container_base, {
    name             = "migrate"
    command          = ["sh", "-c", "php /var/www/html/artisan migrate --force && php /var/www/html/artisan db:seed --force"]
    logConfiguration = { logDriver = "awslogs", options = merge(local.log_options, { "awslogs-stream-prefix" = "migrate" }) }
  })])
}

resource "aws_ecs_service" "web" {
  name                               = "${var.name}-web"
  cluster                            = aws_ecs_cluster.this.id
  task_definition                    = aws_ecs_task_definition.web.arn
  desired_count                      = var.running ? 1 : 0
  launch_type                        = "FARGATE"
  enable_execute_command             = true
  health_check_grace_period_seconds  = 60
  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  network_configuration {
    subnets          = var.public_subnet_ids
    security_groups  = [var.app_security_group_id]
    assign_public_ip = true
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.web.arn
    container_name   = "web"
    container_port   = 8080
  }

  # CI registers new revisions with the new image.
  lifecycle {
    ignore_changes = [task_definition]
  }

  depends_on = [aws_lb_listener.https]
}

# Stop-then-start: two schedulers must never run at once.
resource "aws_ecs_service" "worker" {
  name                               = "${var.name}-worker"
  cluster                            = aws_ecs_cluster.this.id
  task_definition                    = aws_ecs_task_definition.worker.arn
  desired_count                      = var.running ? 1 : 0
  launch_type                        = "FARGATE"
  enable_execute_command             = true
  deployment_minimum_healthy_percent = 0
  deployment_maximum_percent         = 100

  network_configuration {
    subnets          = var.public_subnet_ids
    security_groups  = [var.app_security_group_id]
    assign_public_ip = true
  }

  lifecycle {
    ignore_changes = [task_definition]
  }
}
