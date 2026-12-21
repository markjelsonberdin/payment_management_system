FROM php:8.4-apache-bookworm

# SMS2 Academic Finance Microservice (Phase 4 — Fee Setup + Billing Management)
# Exposes /internal/v1/academic-finance/* over S0-7 HMAC-SHA256 authenticated HTTP.
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/academic-finance/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/academic-finance/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/academic-finance /var/www/html/services/academic-finance
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/outbox/ServiceEventOutbox.php /var/www/html/modules/payment/includes/outbox/ServiceEventOutbox.php
COPY modules/payment/includes/PublishedFeeScheduleReader.php /var/www/html/modules/payment/includes/PublishedFeeScheduleReader.php
COPY modules/payment/includes/FeeSchedulePublishedReader.php /var/www/html/modules/payment/includes/FeeSchedulePublishedReader.php

EXPOSE 8000
CMD ["apache2-foreground"]
