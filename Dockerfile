FROM php:8.4-cli-alpine

LABEL org.opencontainers.image.title="Better Tinker" \
      org.opencontainers.image.description="Interactive PHP & Laravel Code Runner Studio (Local & Docker Sidecar)"

# Install common Laravel PHP extensions + docker-cli + procps (for clean process signals)
RUN apk add --no-cache \
        bash \
        docker-cli \
        procps \
        icu-dev \
        libzip-dev \
        oniguruma-dev \
        postgresql-dev \
        sqlite-dev \
    && docker-php-ext-install \
        bcmath \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        pdo_sqlite \
        zip

WORKDIR /opt/better-tinker

COPY . /opt/better-tinker

RUN chmod +x /opt/better-tinker/bin/better-tinker \
    && mkdir -p /opt/better-tinker/storage /workspace

ENV BETTER_TINKER_HOST=0.0.0.0 \
    BETTER_TINKER_PORT=4040 \
    BETTER_TINKER_DEFAULT_PATH=/workspace \
    PHP_CLI_SERVER_WORKERS=4

EXPOSE 4040

# Route container startup through the launcher so BETTER_TINKER_HOST/PORT/TOKEN
# env vars and startup access-token logging work consistently across restarts.
CMD ["/opt/better-tinker/bin/better-tinker", "--no-open"]

# Auth may be required, so probe the listening socket rather than an HTTP route.
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
  CMD php -r '$s = @fsockopen("127.0.0.1", (int) (getenv("BETTER_TINKER_PORT") ?: 4040)); exit($s ? 0 : 1);'
