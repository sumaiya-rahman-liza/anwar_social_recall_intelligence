# ============================================================
#  Anwar Social Listening
#
#  Raw PHP on Apache. No Composer, no node, no build step -- the
#  same app runs unchanged from this image, from a BT-Panel Apache
#  on the office Windows box, or from an FTP upload. That was a
#  design constraint, not an accident, and the Dockerfile is short
#  because of it.
# ============================================================
FROM php:8.2-apache

# pdo_mysql is the only extension the app actually needs. intl and
# mbstring matter because half the content is Bangla, and gd is there
# for future chart export -- all three are cheap.
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      libicu-dev libonig-dev libzip-dev default-mysql-client \
 && docker-php-ext-configure intl \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl mbstring zip opcache \
 && apt-get purge -y --auto-remove libicu-dev libonig-dev libzip-dev \
 && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite headers

# public/ is the web root. app/, bin/, database/, tools/ and .env sit
# above it and are unreachable from a browser.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
COPY docker/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini    /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p storage/logs storage/keys \
 && chown -R www-data:www-data storage \
 && chmod -R 775 storage

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/login.php") ? 0 : 1);'

ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
