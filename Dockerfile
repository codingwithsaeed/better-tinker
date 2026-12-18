FROM php:8.4-cli-alpine

LABEL org.opencontainers.image.title="Better Tinker" \
      org.opencontainers.image.description="Interactive PHP & Laravel Code Runner Studio (Local & Docker Sidecar)"

# Install common Laravel PHP extensions + docker-cli (for sibling container execution via docker.sock)
RUN apk add --no-cache \
        bash \
        docker-cli \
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

# The launcher enables opcache for CLI; the container must too (same 4-worker server).
CMD ["php", "-d", "memory_limit=512M", "-d", "opcache.enable_cli=1", "-S", "0.0.0.0:4040", "-t", "/opt/better-tinker/public", "/opt/better-tinker/router.php"]

# Auth may be required, so probe the listening socket rather than an HTTP route.
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
  CMD php -r '$s = @fsockopen("127.0.0.1", 4040); exit($s ? 0 : 1);'
