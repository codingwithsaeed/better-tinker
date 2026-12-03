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

CMD ["php", "-d", "memory_limit=512M", "-S", "0.0.0.0:4040", "-t", "/opt/better-tinker/public", "/opt/better-tinker/router.php"]
