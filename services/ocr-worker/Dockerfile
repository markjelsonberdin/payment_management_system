FROM php:8.4-apache-bookworm

# SMS2 OCR Worker Microservice (Extraction Package 2)
# Consumes explicit manual `evidence.ocr_requested` events from S0-5 outbox; zero auto-OCR on upload.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j2 pdo_mysql gd opcache \
    && rm -rf /var/lib/apt/lists/* \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/ocr-worker/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/ocr-worker/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
    && a2enconf service-public \
    && a2enmod headers rewrite

RUN { \
        echo 'display_errors=Off'; \
        echo 'display_startup_errors=Off'; \
        echo 'log_errors=On'; \
        echo 'expose_php=Off'; \
    } > /usr/local/etc/php/conf.d/service-production.ini

WORKDIR /var/www/html
COPY services/_shared /var/www/html/services/_shared
COPY services/ocr-worker /var/www/html/services/ocr-worker
COPY includes/StructuredActivityAuditWriter.php /var/www/html/includes/StructuredActivityAuditWriter.php
COPY modules/payment/includes/ServiceSettingsRepository.php /var/www/html/modules/payment/includes/ServiceSettingsRepository.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php /var/www/html/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/PaymentNotificationService.php /var/www/html/modules/payment/includes/PaymentNotificationService.php
COPY modules/payment/includes/ledger/PaymentLedgerPosting.php /var/www/html/modules/payment/includes/ledger/PaymentLedgerPosting.php
COPY modules/payment/includes/ocr /var/www/html/modules/payment/includes/ocr
COPY modules/payment/includes/outbox /var/www/html/modules/payment/includes/outbox

EXPOSE 8000
CMD ["apache2-foreground"]
