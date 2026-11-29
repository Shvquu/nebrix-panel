# syntax=docker/dockerfile:1
#
# Nebrix Panel – production image (PHP 8.4 + Apache).
# Build from the repository root:  docker build -f .docker/Dockerfile -t nebrix-panel .

# ---------------------------------------------------------------- dependencies
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# The composer image has no pdo_mysql; the runtime stage below installs it.
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress --ignore-platform-req=ext-pdo_mysql
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

# --------------------------------------------------------------------- runtime
FROM php:8.4-apache AS runtime

# GD with JPEG, WebP, AVIF and FreeType: responsive AVIF/WebP variants of
# uploaded images (DOCUMENTATION/PERFORMANCE.md). Only the runtime
# libraries stay in the image; the -dev packages are removed after the build.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev libavif-dev libfreetype-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp --with-avif --with-freetype; \
    docker-php-ext-install -j"$(nproc)" gd pdo_mysql opcache; \
    apt-mark auto '.*' > /dev/null; \
    [ -z "$savedAptMark" ] || apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local/lib/php/extensions -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -r 'foreach (["imagewebp", "imageavif", "imagejpeg"] as $f) { if (!function_exists($f)) { fwrite(STDERR, "GD without $f\n"); exit(1); } }'

RUN a2enmod rewrite headers brotli deflate filter \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY .docker/php/nebrix.ini "$PHP_INI_DIR/conf.d/zz-nebrix.ini"
COPY .docker/apache/nebrix.conf /etc/apache2/sites-available/000-default.conf
COPY .docker/apache/security.conf /etc/apache2/conf-available/security.conf
# Brotli/gzip and long-lived caching of versioned assets (DOCUMENTATION/PERFORMANCE.md).
# Debian's default deflate.conf is emptied: it would gzip before Brotli gets a chance.
COPY .docker/apache/performance.conf /etc/apache2/conf-available/performance.conf
RUN : > /etc/apache2/mods-available/deflate.conf \
    && a2enconf performance

WORKDIR /var/www/nebrix
COPY --from=vendor --chown=root:root /app /var/www/nebrix

# Only storage/ and public/uploads/ are writable by the web server user.
RUN rm -rf .git tests .docker/Dockerfile \
    && mkdir -p storage/logs storage/cache storage/invoices storage/attachments storage/uploads/marketing public/uploads/branding \
    && chown -R www-data:www-data storage public/uploads \
    && chmod -R u=rwX,g=rX,o= storage public/uploads

USER www-data
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/health") === false ? 1 : 0);'
