FROM php:8.4-apache-bookworm

# SMS2 School Sales Microservice (Phase 9)
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/school-sales/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/school-sales/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/school-sales /var/www/html/services/school-sales
COPY includes/StructuredActivityAuditWriter.php /var/www/html/includes/StructuredActivityAuditWriter.php
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/ledger/PaymentLedgerPosting.php /var/www/html/modules/payment/includes/ledger/PaymentLedgerPosting.php
COPY modules/payment/includes/OfficialReceiptService.php /var/www/html/modules/payment/includes/OfficialReceiptService.php
COPY modules/payment/includes/SchoolSalesCategoryManagementService.php /var/www/html/modules/payment/includes/SchoolSalesCategoryManagementService.php
COPY modules/payment/includes/CashierSchoolSalesCatalogService.php /var/www/html/modules/payment/includes/CashierSchoolSalesCatalogService.php
COPY modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php /var/www/html/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php
COPY modules/payment/includes/PaymentNotificationService.php /var/www/html/modules/payment/includes/PaymentNotificationService.php
COPY modules/payment/includes/SchoolSalesInventoryAlertService.php /var/www/html/modules/payment/includes/SchoolSalesInventoryAlertService.php
COPY modules/payment/includes/SchoolSalesInventoryService.php /var/www/html/modules/payment/includes/SchoolSalesInventoryService.php
COPY modules/payment/includes/CashSaleService.php /var/www/html/modules/payment/includes/CashSaleService.php
COPY modules/payment/includes/CashierSaleVoidService.php /var/www/html/modules/payment/includes/CashierSaleVoidService.php
COPY modules/payment/includes/SchoolSalesDailyClosingService.php /var/www/html/modules/payment/includes/SchoolSalesDailyClosingService.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/outbox /var/www/html/modules/payment/includes/outbox

EXPOSE 8000
CMD ["apache2-foreground"]
