FROM php:8.4-cli

# Install system dependencies, LibreOffice, and 1:1 MS-compatible metric fonts
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    ca-certificates \
    libreoffice-writer \
    fonts-liberation \
    fonts-crosextra-carlito \
    fonts-crosextra-caladea \
    fontconfig \
    && docker-php-ext-install \
    pdo_mysql \
    zip \
    gd \
    bcmath \
    pcntl \
    && fc-cache -f -v \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY . .

ENV COMPOSER_PROCESS_TIMEOUT=600

RUN composer install \
    --prefer-dist \
    --no-dev \
    --optimize-autoloader \
    --no-interaction

# Prepare storage directories and set permissions
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/app/public \
    && chmod -R 775 storage bootstrap/cache

# Startup: 
# 1. Clear & cache config/routes
# 2. Run migrations
# 3. Create Passport keys with strict 600 permissions (prevents CryptKey 500 error)
# 4. Create Passport clients non-interactively
# 5. Start Laravel server
CMD ["sh", "-c", "php artisan config:clear && php artisan config:cache && php artisan route:cache && php artisan migrate --force && php artisan passport:keys --force && (chmod 600 storage/oauth-*.key 2>/dev/null || true) && php artisan passport:client --personal --name='Personal Access Client' --no-interaction && php artisan passport:client --password --name='Password Grant Client' --provider='users' --no-interaction && php artisan serve --host=0.0.0.0 --port=${PORT:-10000}"]