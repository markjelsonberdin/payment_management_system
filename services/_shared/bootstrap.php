<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-01): Shared Microservice Toolkit Bootstrap.
 *
 * Single clean entrypoint consumable by all 10 ADR-001 services under `services/*`
 * without copy-paste drift:
 * - PaymentMoney (exact integer-centavo monetary math — zero floats)
 * - ServiceRequestAuthentication & ServiceGatewayMiddleware (S0-7 HMAC auth + rate limits)
 * - ServiceEventOutbox (S0-5 transactional outbox writer/reader)
 * - ServiceCorrelation (UUID v4 `X-Correlation-Id` enforcement)
 * - ServiceStructuredLogger (redacted JSON stderr logging)
 * - ServiceJsonResponse & ServiceHttpKernel (safe HTTP front controller)
 */

$sms2RepoRoot = dirname(__DIR__, 2);

require_once $sms2RepoRoot . '/modules/payment/includes/PaymentMoney.php';
require_once $sms2RepoRoot . '/modules/payment/includes/ServiceRequestAuthentication.php';
require_once $sms2RepoRoot . '/modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once $sms2RepoRoot . '/modules/payment/includes/outbox/ServiceEventOutbox.php';
require_once __DIR__ . '/ServiceCorrelation.php';
require_once __DIR__ . '/ServiceStructuredLogger.php';
require_once __DIR__ . '/ServiceJsonResponse.php';
require_once __DIR__ . '/ServiceHttpKernel.php';
