FROM php:8.4-apache-bookworm

# SMS2 uses MariaDB/MySQL through PDO. The official PHP image already
# provides mbstring, curl, openssl, json, and fileinfo.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev \
    && docker-php-ext-install -j2 pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/* \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && a2enmod headers rewrite

# The image ships no php.ini. Keep errors out of responses, and let uploads
# reach the 5 MB limit the receipt and bank statement forms enforce.
RUN { \
        echo 'display_errors=Off'; \
        echo 'display_startup_errors=Off'; \
        echo 'log_errors=On'; \
        echo 'expose_php=Off'; \
        echo 'upload_max_filesize=5M'; \
        echo 'post_max_size=8M'; \
    } > /usr/local/etc/php/conf.d/sms2-production.ini

WORKDIR /var/www/html
COPY . /var/www/html/

# vendor/ is tracked in this repository, so the deployment does not need
# to download Composer packages. Fail the build if required pieces are absent.
RUN php -r 'foreach (["pdo_mysql", "mbstring", "curl", "openssl", "json", "fileinfo", "zip"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing PHP extension: $ext\n"); exit(1); } }' \
    && php -r 'require "vendor/autoload.php";' \
    && mkdir -p storage/keys storage/uploads storage/backups uploads/receipts \
    && chown -R www-data:www-data storage uploads/receipts

EXPOSE 8000
CMD ["apache2-foreground"]
