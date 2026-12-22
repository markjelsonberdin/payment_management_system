FROM php:8.4-apache-bookworm

# SMS2 Payment Concern Microservice (Phase 7)
RUN docker-php-ext-install -j2 pdo_mysql opcache \
    && sed -ri 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:8000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/services/payment-concern/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/services/payment-concern/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/service-public.conf \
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
COPY services/payment-concern /var/www/html/services/payment-concern
COPY modules/payment/includes/PaymentMoney.php /var/www/html/modules/payment/includes/PaymentMoney.php
COPY modules/payment/includes/PaymentAllocationService.php /var/www/html/modules/payment/includes/PaymentAllocationService.php
COPY modules/payment/includes/PaymentNotificationService.php /var/www/html/modules/payment/includes/PaymentNotificationService.php
COPY modules/payment/includes/PaymentReportingScope.php /var/www/html/modules/payment/includes/PaymentReportingScope.php
COPY modules/payment/includes/StudentCreditLedgerService.php /var/www/html/modules/payment/includes/StudentCreditLedgerService.php
COPY modules/payment/includes/BillingCorrectionRequestService.php /var/www/html/modules/payment/includes/BillingCorrectionRequestService.php
COPY modules/payment/includes/PaymentConcernAvailabilityService.php /var/www/html/modules/payment/includes/PaymentConcernAvailabilityService.php
COPY modules/payment/includes/PaymentConcernBankMatchingService.php /var/www/html/modules/payment/includes/PaymentConcernBankMatchingService.php
COPY modules/payment/includes/PaymentConcernWorkflowService.php /var/www/html/modules/payment/includes/PaymentConcernWorkflowService.php
COPY modules/payment/includes/ServiceRequestAuthentication.php /var/www/html/modules/payment/includes/ServiceRequestAuthentication.php
COPY modules/payment/includes/gateway/ServiceGatewayMiddleware.php /var/www/html/modules/payment/includes/gateway/ServiceGatewayMiddleware.php
COPY modules/payment/includes/ledger /var/www/html/modules/payment/includes/ledger
COPY modules/payment/includes/outbox /var/www/html/modules/payment/includes/outbox

EXPOSE 8000
CMD ["apache2-foreground"]
