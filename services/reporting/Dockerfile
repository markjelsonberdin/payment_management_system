FROM php:8.4-apache-bookworm

# SMS2 Reporting & Analytics Microservice (Phase 10 — Strictly Read-Only)
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/reporting/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/reporting/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/reporting /var/www/html/services/reporting
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/PaymentReportingScope.php /var/www/html/modules/payment/includes/PaymentReportingScope.php
COPY modules/payment/includes/AccountingReportingPeriod.php /var/www/html/modules/payment/includes/AccountingReportingPeriod.php
COPY modules/payment/includes/AccountingReportingService.php /var/www/html/modules/payment/includes/AccountingReportingService.php
COPY modules/payment/includes/AccountingOfficerDashboardService.php /var/www/html/modules/payment/includes/AccountingOfficerDashboardService.php
COPY modules/payment/includes/PaymentAdminReportingService.php /var/www/html/modules/payment/includes/PaymentAdminReportingService.php
COPY modules/payment/includes/SchoolSalesInventoryService.php /var/www/html/modules/payment/includes/SchoolSalesInventoryService.php
COPY modules/payment/includes/SchoolSalesDailyClosingService.php /var/www/html/modules/payment/includes/SchoolSalesDailyClosingService.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/outbox /var/www/html/modules/payment/includes/outbox

EXPOSE 8000
CMD ["apache2-foreground"]
