<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';

/**
 * External REST API Controller — SMS2 Core Notifications (`/api/v1/notifications/*`, closes V-07).
 */
final class NotificationsRestController
{
    public function __construct(private readonly PDO $pdo) {}

    public function listNotifications(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $userId = (int) ($request->query['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new GatewayRouteException('INVALID_USER_ID', 'Query parameter user_id is required.', 400);
        }
        $unreadOnly = ((string) ($request->query['unread_only'] ?? '0')) === '1';
        $limit = max(1, min(100, (int) ($request->query['limit'] ?? 30)));

        $sql = 'SELECT notification_id, recipient_user_id, event_key, title, body, target_url, created_at, read_at
                FROM payment_notifications
                WHERE recipient_user_id = ?';
        if ($unreadOnly) {
            $sql .= ' AND read_at IS NULL';
        }
        $sql .= ' ORDER BY created_at DESC, notification_id DESC LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return new GatewayHttpResponse(
            200,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => [
                    'user_id' => $userId,
                    'count' => count($items),
                    'items' => $items,
                ],
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }

    public function markRead(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $userId = (int) ($body['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new GatewayRouteException('INVALID_USER_ID', 'user_id is required.', 400);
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

        return new GatewayHttpResponse(
            200,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => [
                    'user_id' => $userId,
                    'marked_count' => $stmt->rowCount(),
                ],
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }
}
