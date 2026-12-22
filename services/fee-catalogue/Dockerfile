FROM php:8.4-apache-bookworm

# SMS2 Fee Catalogue & Policy Microservice (Extraction Package 3)
# Exposes /internal/v1/terms/{termId}/published-fee-schedule (FS-T11), /internal/v1/fee-policy (S0-6),
# and /internal/v1/school-sales/catalog over S0-7 HMAC-SHA256 authenticated HTTP.
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/fee-catalogue/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/fee-catalogue/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/fee-catalogue /var/www/html/services/fee-catalogue
COPY modules/payment/includes/outbox/ServiceEventOutbox.php /var/www/html/modules/payment/includes/outbox/ServiceEventOutbox.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/PublishedFeeScheduleReader.php /var/www/html/modules/payment/includes/PublishedFeeScheduleReader.php
COPY modules/payment/includes/FeeSchedulePublishedReader.php /var/www/html/modules/payment/includes/FeeSchedulePublishedReader.php
COPY modules/payment/includes/ServiceSettingsRepository.php /var/www/html/modules/payment/includes/ServiceSettingsRepository.php

EXPOSE 8000
CMD ["apache2-foreground"]
