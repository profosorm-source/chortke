# FIX-C110 (یافتهٔ ۱۱۰): pin نسخهٔ patch به‌جای تگ متغیر — قبلاً php:8.4-fpm-alpine
# با هر minor/patch جدید بی‌سروصدا تغییر می‌کرد (bloat در بازبیلد + ریسک break).
FROM php:8.4.13-fpm-alpine

# Install system dependencies
# (+ fcgi: برای HEALTHCHECK زیر — cgi-fcgi پینگ FPM)
RUN apk add --no-cache \
    bash \
    git \
    curl \
    dcron \
    fcgi \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libwebp-dev \
    zlib-dev \
    libzip-dev \
    oniguruma-dev \
    icu-dev \
    $PHPIZE_DEPS

# Configure and install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        zip \
        opcache \
        gd \
        intl \
        bcmath

# Install and enable Redis via PECL
# FIX-M3-15: pin the PECL extension version (was unpinned `pecl install redis`)
RUN pecl install redis-6.1.0 \
    && docker-php-ext-enable redis

# Get latest Composer
# FIX-C110: pin نسخهٔ composer (تگ 2.8) به‌جای latest
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy custom PHP configurations
COPY docker/php/custom.ini /usr/local/etc/php/conf.d/custom.ini

# Copy composer files and install dependencies
COPY composer.json composer.lock* /var/www/html/
RUN composer install --no-dev --no-scripts --optimize-autoloader --no-interaction \
    # FIX-M3-02 (gate): verify every composer platform requirement (ext-*/php)
    # against the actual image BEFORE the build continues — a missing runtime
    # extension now fails the build loudly instead of at first boot.
    && composer check-platform-reqs --no-dev

# Copy application code
COPY --chown=www-data:www-data . /var/www/html

# Set proper execution permissions for storage
RUN mkdir -p /var/www/html/storage/logs /var/www/html/storage/cache /var/www/html/storage/sessions /var/www/html/storage/exports /var/www/html/storage/backups /var/www/html/storage/email_fallback \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod -R 700 /var/www/html/storage

USER www-data

# FIX-C110 (یافتهٔ ۱۱۰): healthcheck فایل‌مبنا — php-fpm master می‌تواند زنده باشد
# در حالی که pool کارگرها گیر کرده است؛ probe واقعی از مسیر پینگ FPM می‌گذرد.
# (CGI_BINARY پینگ fcgi را به سوکت 9000 می‌فرستد؛ cgi-fcgi در php:alpine موجود است.)
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD SCRIPT_NAME=/status SCRIPT_NAME_PING=1 REQUEST_METHOD=GET \
        cgi-fcgi -bind -connect 127.0.0.1:9000 2>/dev/null | grep -q "status: 403\|status: 200" || exit 1

# Expose port 9000 and start php-fpm server
EXPOSE 9000
CMD ["php-fpm"]
