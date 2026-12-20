<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/outbox/OutboxDispatcher.php';

/**
 * Extraction Package 1: Decoupled SMS2 Notification Microservice.
 *
 * Responsibilities:
 * - Serves `/api/v1/notifications` (GET) and `/api/v1/notifications/read` (POST) authenticated via S0-7 HMAC (`notifications:read`).
 * - Consumes `payment.posted` and `billing.notification_requested` from S0-5 `service_event_outbox`.
 * - Decoupled from SMS2 Core `includes/mail.php`: optional outbound SMTP/webhook relay is injected via
 *   `NotificationChannelAdapter` interface.
 * - Rollback: point Strangler Gateway back to monolith `StranglerGatewayRouter` (zero schema changes).
 */
interface NotificationChannelAdapter
{
    /** @param array<string,mixed> $message */
    public function send(array $message): bool;
}

final class LogOnlyNotificationAdapter implements NotificationChannelAdapter
{
    /** @var list<array<string,mixed>> */
    public array $sent = [];

    public function send(array $message): bool
    {
        $this->sent[] = $message;
        return true;
    }
}

final class NotificationServiceApp
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        private readonly ?NotificationChannelAdapter $externalChannel = null
    ) {}

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path(), '/') ?: '/';
        $cid = (string) ($request->headers['X-Correlation-Id'] ?? $request->headers['x-correlation-id'] ?? '');

        try {
            if ($method === 'GET' && $path === '/api/v1/notifications') {
                $caller = $this->middleware->authenticate($request, 'notifications:read');
                $userId = (int) ($request->query['user_id'] ?? 0);
                if ($userId <= 0) {
                    return $this->error(400, 'INVALID_USER_ID', 'Query parameter user_id is required.', $caller->correlationId);
                }
                $unreadOnly = ((string) ($request->query['unread_only'] ?? '0')) === '1';
                $limit = max(1, min(100, (int) ($request->query['limit'] ?? 30)));
                $sql = 'SELECT notification_id, recipient_user_id, event_key, title, body, target_url, created_at, read_at
                        FROM payment_notifications WHERE recipient_user_id = ?';
                if ($unreadOnly) {
                    $sql .= ' AND read_at IS NULL';
                }
                $sql .= ' ORDER BY created_at DESC, notification_id DESC LIMIT ' . $limit;
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$userId]);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

                return $this->ok($caller, [
                    'service' => 'sms2-notification-service',
                    'user_id' => $userId,
                    'count' => count($items),
                    'items' => $items,
                ]);
            }

            if ($method === 'POST' && $path === '/api/v1/notifications/read') {
                $caller = $this->middleware->authenticate($request, 'notifications:read');
                $body = $request->jsonBody();
                $userId = (int) ($body['user_id'] ?? 0);
                if ($userId <= 0) {
                    return $this->error(400, 'INVALID_USER_ID', 'user_id is required.', $caller->correlationId);
                }
                $eventKey = trim((string) ($body['event_key'] ?? ''));
                if ($eventKey !== '') {
                    $stmt = $this->pdo->prepare(
                        'UPDATE payment_notifications SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP) WHERE recipient_user_id = ? AND event_key = ?'
                    );
                    $stmt->execute([$userId, $eventKey]);
                } else {
                    $stmt = $this->pdo->prepare(
                        'UPDATE payment_notifications SET read_at = CURRENT_TIMESTAMP WHERE recipient_user_id = ? AND read_at IS NULL'
                    );
                    $stmt->execute([$userId]);
                }
                return $this->ok($caller, [
                    'service' => 'sms2-notification-service',
                    'user_id' => $userId,
                    'marked_count' => $stmt->rowCount(),
                ]);
            }

            return $this->error(404, 'ROUTE_NOT_FOUND', 'Notification endpoint not found.', $cid);
        } catch (ServiceAuthException $e) {
            return $this->error($e->httpStatus, $e->errorCode, 'Authentication rejected.', $cid);
        } catch (GatewayRouteException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $cid);
        } catch (Throwable $e) {
            error_log('NotificationServiceApp error: ' . $e->getMessage());
            return $this->error(500, 'NOTIFICATION_SERVICE_ERROR', 'Notification service error.', $cid);
        }
    }

    /**
     * Drains one batch of notification outbox events (`payment.posted` & `billing.notification_requested`).
     *
     * @return array<string,int|string>
     */
    public function consumeOutboxBatch(string $workerId, int $limit = 25): array
    {
        $dispatcher = new OutboxDispatcher($this->pdo);
        $channel = $this->externalChannel;
        if ($channel !== null) {
            $basePayment = function (array $event) use ($channel): string {
                $p = $event['payload'] ?? [];
                $exact = PaymentMoney::fromDecimalString((string) ($p['amount'] ?? '0.00'))->toDecimalString();
                (new PaymentNotificationService($this->pdo))->notifyVerifiedPayment(
                    (int) ($p['student_id'] ?? 0),
                    (int) ($p['payment_id'] ?? 0),
                    $exact,
                    (string) ($p['channel'] ?? 'Payment'),
                    (string) ($p['reference_number'] ?? '')
                );
                $channel->send(['type' => 'payment.posted', 'payment_id' => (int) ($p['payment_id'] ?? 0), 'amount' => $exact]);
                return 'Delivered inbox + external channel for Payment #' . (int) ($p['payment_id'] ?? 0);
            };
            $dispatcher->registerHandler(ServiceEventOutbox::EVENT_PAYMENT_POSTED, $basePayment);
        }

        $r1 = $dispatcher->dispatchOnce($workerId, $limit, null, ServiceEventOutbox::EVENT_PAYMENT_POSTED);
        $r2 = $dispatcher->dispatchOnce($workerId, $limit, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION);

        return [
            'worker_id' => $workerId,
            'processed' => (int) $r1['processed'] + (int) $r2['processed'],
            'delivered' => (int) $r1['delivered'] + (int) $r2['delivered'],
            'failed' => (int) $r1['failed'] + (int) $r2['failed'],
            'dead_lettered' => (int) $r1['dead_lettered'] + (int) $r2['dead_lettered'],
        ];
    }

    /** @param array<string,mixed> $data */
    private function ok(VerifiedServiceCaller $caller, array $data, int $status = 200): GatewayHttpResponse
    {
        return new GatewayHttpResponse($status, ['ok' => true, 'correlation_id' => $caller->correlationId, 'data' => $data], ['X-Correlation-Id' => $caller->correlationId]);
    }

    private function error(int $status, string $code, string $message, string $cid): GatewayHttpResponse
    {
        return new GatewayHttpResponse($status, ['ok' => false, 'error' => $code, 'message' => $message, 'correlation_id' => $cid !== '' ? $cid : null]);
    }
}
