FROM php:8.4-apache-bookworm

# SMS2 Identity & Access Microservice (ADR-001 Service #1 — Phase 2)
# Owns 11 pms_core_db tables (users, roles, role_permissions, MFA/TOTP, passkeys, lockouts, rate limits).
# Zero access to payment_db; zero runtime DDL.
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/identity/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/identity/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/identity /var/www/html/services/identity
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/outbox/ServiceEventOutbox.php /var/www/html/modules/payment/includes/outbox/ServiceEventOutbox.php

EXPOSE 8000
CMD ["apache2-foreground"]
