<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../includes/security.php';

final class PaymentSecurityMonitoringService
{
    public const MANAGED_ROLES = ['accounting_manager', 'accounting_admin', 'accounting_officer', 'cashier'];
    public const PAGE_SIZES = [25, 50, 100];
    public const FAILED_SIGN_IN_ALERT = 5;
    public const ACCESS_DENIED_ALERT = 5;
    public const EXPORT_ALERT = 10;
    public const SIGN_IN_IPS_ALERT = 3;
    public const IP_ACCOUNTS_ALERT = 3;
    public const IP_FAILURES_ALERT = 20;
    public const OFFICE_HOUR_START = 8;
    public const OFFICE_HOUR_END = 18;
    private const ALERT_WINDOW_ROWS = 20000;
    private const FAILED_SIGN_IN_ACTIONS = ['login_failed', 'login_2fa_failed'];
    private const SECURITY_CHANGE_ACTIONS = [
        'PAYMENT_USER_CREATED', 'PAYMENT_USER_ROLE_CHANGED', 'PAYMENT_USER_ACTIVATED', 'PAYMENT_USER_DEACTIVATED',
        'PAYMENT_USER_UNLOCKED', 'PAYMENT_USER_PASSWORD_RESET', 'PAYMENT_ROLE_PERMISSIONS_UPDATED',
        'PAYMONGO_CREDENTIAL_ACCESSED', 'OCR_CONFIGURATION_UPDATED', 'PAYMENT_FEE_POLICY_UPDATED',
        'authenticator_disabled', 'PASSKEY_REMOVED',
    ];
    private const ROLE_SQL = "('accounting_manager','accounting_admin','accounting_officer','cashier')";
    private const WATCHED_ROLE_SQL = "('accounting_manager','accounting_admin','accounting_officer','cashier','mis_admin')";
    private const EVENT_ALIASES = [
        'login' => ['type' => 'LOGIN_SUCCESS', 'label' => 'Successful sign-in', 'severity' => 'info', 'result' => 'SUCCESS'],
        'login_failed' => ['type' => 'LOGIN_FAILED', 'label' => 'Login failed', 'severity' => 'warning', 'result' => 'DENIED'],
        'login_2fa_failed' => ['type' => 'LOGIN_2FA_FAILED', 'label' => 'Second-factor verification failed', 'severity' => 'warning', 'result' => 'DENIED'],
        'lockout' => ['type' => 'ACCOUNT_LOCKED', 'label' => 'Account locked', 'severity' => 'warning', 'result' => 'LOCKED'],
        'account_locked' => ['type' => 'ACCOUNT_LOCKED', 'label' => 'Sign-in blocked', 'severity' => 'warning', 'result' => 'LOCKED'],
        'session_revoked' => ['type' => 'SESSION_REVOKED', 'label' => 'Session ended by the system', 'severity' => 'warning', 'result' => 'DENIED'],
        'password_reset_request' => ['type' => 'PASSWORD_RESET_REQUESTED', 'label' => 'Password reset requested', 'severity' => 'info', 'result' => 'SUCCESS'],
        'authenticator_enabled' => ['type' => 'AUTHENTICATOR_ENABLED', 'label' => 'Authenticator enabled', 'severity' => 'info', 'result' => 'SUCCESS'],
        'authenticator_disabled' => ['type' => 'AUTHENTICATOR_DISABLED', 'label' => 'Authenticator disabled', 'severity' => 'warning', 'result' => 'SUCCESS'],
        'logout' => ['type' => 'LOGOUT', 'label' => 'Signed out', 'severity' => 'info', 'result' => 'SUCCESS'],
        'password_change' => ['type' => 'PASSWORD_CHANGED', 'label' => 'Password changed', 'severity' => 'info', 'result' => 'SUCCESS'],
        'password_reset' => ['type' => 'PASSWORD_RESET', 'label' => 'Password reset', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PASSKEY_ADDED' => ['type' => 'PASSKEY_ADDED', 'label' => 'Passkey added', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PASSKEY_REMOVED' => ['type' => 'PASSKEY_REMOVED', 'label' => 'Passkey removed', 'severity' => 'warning', 'result' => 'SUCCESS'],
        'PAYMENT_USER_CREATED' => ['type' => 'PAYMENT_USER_CREATED', 'label' => 'Account created', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_UPDATED' => ['type' => 'PAYMENT_USER_UPDATED', 'label' => 'Account updated', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_UNLOCKED' => ['type' => 'PAYMENT_USER_UNLOCKED', 'label' => 'Account unlocked', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_PASSWORD_RESET' => ['type' => 'PAYMENT_USER_PASSWORD_RESET', 'label' => 'Password reset', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_DEACTIVATED' => ['type' => 'PAYMENT_USER_DEACTIVATED', 'label' => 'Account disabled', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_ACTIVATED' => ['type' => 'PAYMENT_USER_ACTIVATED', 'label' => 'Account activated', 'severity' => 'info', 'result' => 'SUCCESS'],
        'PAYMENT_USER_ROLE_CHANGED' => ['type' => 'PAYMENT_USER_ROLE_CHANGED', 'label' => 'Payment role changed', 'severity' => 'info', 'result' => 'SUCCESS'],
        'accounting_user_password_reset' => ['type' => 'PAYMENT_USER_PASSWORD_RESET', 'label' => 'Password reset', 'severity' => 'info', 'result' => 'SUCCESS'],
        'accounting_user_status' => ['type' => 'PAYMENT_USER_STATUS_CHANGED', 'label' => 'Account status changed', 'severity' => 'info', 'result' => 'SUCCESS'],
        'managed_bulk_approve' => ['type' => 'MANAGED_BULK_RUN_APPROVED', 'label' => 'Managed Bulk Billing run approved', 'severity' => 'info', 'result' => 'SUCCESS'],
        'cashier_sale_void_requested' => ['type' => 'CASHIER_SALE_VOID_REQUESTED', 'label' => 'Cashier requested School Sale refund', 'severity' => 'warning', 'result' => 'SUCCESS'],
        'cashier_sale_void_approved' => ['type' => 'CASHIER_SALE_VOID_APPROVED', 'label' => 'Manager approved School Sale refund', 'severity' => 'warning', 'result' => 'SUCCESS'],
        'cashier_sale_void_rejected' => ['type' => 'CASHIER_SALE_VOID_REJECTED', 'label' => 'Manager rejected School Sale refund', 'severity' => 'info', 'result' => 'SUCCESS'],
        'cashier_sale_void_executed' => ['type' => 'CASHIER_SALE_VOID_EXECUTED', 'label' => 'Cashier executed approved School Sale refund', 'severity' => 'warning', 'result' => 'SUCCESS'],
    ];
    /** What staff did themselves. These always belong to the person who acted. */
    private const ACTIVITY_ALIASES = [
        'student_record_viewed' => ['type' => 'STUDENT_RECORD_VIEWED', 'label' => 'Student record opened', 'severity' => 'info', 'result' => 'SUCCESS'],
        'access_denied' => ['type' => 'ACCESS_DENIED', 'label' => 'Access denied', 'severity' => 'warning', 'result' => 'DENIED'],
        'csrf_failed' => ['type' => 'REQUEST_REJECTED', 'label' => 'Request rejected', 'severity' => 'warning', 'result' => 'DENIED'],
        'data_export' => ['type' => 'DATA_EXPORT', 'label' => 'Data exported', 'severity' => 'info', 'result' => 'SUCCESS'],
        'receipt_viewed' => ['type' => 'RECEIPT_VIEWED', 'label' => 'Receipt evidence opened', 'severity' => 'info', 'result' => 'SUCCESS'],
        'MIS_ADMIN_CONFIRMATION_FAILED' => ['type' => 'PASSWORD_CONFIRMATION_FAILED', 'label' => 'Password confirmation failed', 'severity' => 'warning', 'result' => 'DENIED'],
    ];
    private const OTHER_ACTION_TYPE = 'STAFF_ACTION';

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?DateTimeImmutable $clock = null,
        private readonly bool $ipReliable = false
    ) {
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function load(array $filters): array
    {
        $filters = $this->validateFilters($filters);
        return [
            'summary' => $this->summary(),
            'personnel' => $this->personnel($filters),
            'events' => $this->events($filters),
            'global_anonymous_attempts' => $this->globalAnonymousAttempts(),
            'behavior_alerts' => $this->behaviorAlerts(),
            'filters' => $filters,
            'meta' => [
                'managed_roles' => self::MANAGED_ROLES,
                'page_sizes' => self::PAGE_SIZES,
                'active_session_count_available' => false,
                'personnel_options' => $this->personnelOptions(),
                'ip_reliable' => $this->ipReliable,
                'append_only' => $this->appendOnlyActive(),
            ],
        ];
    }

    /** @return array<string,int> */
    public function summary(): array
    {
        $rows = $this->pdo->query(
            'SELECT status, failed_login_attempts, locked_until FROM users WHERE role_key IN ' . self::ROLE_SQL
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $summary = ['locked_accounts' => 0, 'accounts_with_failed_attempts' => 0,
            'disabled_accounts' => 0, 'recent_session_revocations' => 0];
        foreach ($rows as $row) {
            $state = $this->deriveState($row);
            if ($state['security_state'] === 'LOCKED') $summary['locked_accounts']++;
            if ((int) ($row['failed_login_attempts'] ?? 0) > 0) $summary['accounts_with_failed_attempts']++;
            if ($state['administrative_state'] === 'INACTIVE') $summary['disabled_accounts']++;
        }
        $summary['recent_session_revocations'] = $this->recentSessionRevocations();
        $summary += $this->recentAuthenticationAlerts();
        return $summary;
    }

    /** @return array{recent_failed_sign_ins_24h:int,recent_lockouts_24h:int} */
    private function recentAuthenticationAlerts(): array
    {
        $users = $this->managedUsers();
        $userMarks = $users === [] ? 'NULL' : implode(',', array_fill(0, count($users), '?'));
        $since = $this->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "SELECT action, COUNT(*) AS event_count FROM activity_logs
             WHERE action IN ('login_failed','login_2fa_failed','lockout','account_locked') AND created_at >= ?
               AND user_id IN ($userMarks)
             GROUP BY action"
        );
        $stmt->execute(array_merge([$since], array_keys($users)));
        $counts = ['recent_failed_sign_ins_24h' => 0, 'recent_lockouts_24h' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (in_array($row['action'], ['lockout', 'account_locked'], true)) $counts['recent_lockouts_24h'] += (int) $row['event_count'];
            else $counts['recent_failed_sign_ins_24h'] += (int) $row['event_count'];
        }
        return $counts;
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function personnel(array $filters): array
    {
        $where = ['role_key IN ' . self::ROLE_SQL];
        $params = [];
        if ($filters['role'] !== '') { $where[] = 'role_key = ?'; $params[] = $filters['role']; }
        if ($filters['search'] !== '') {
            $where[] = '(LOWER(full_name) LIKE ? OR LOWER(username) LIKE ? OR LOWER(email) LIKE ?)';
            $needle = '%' . strtolower($filters['search']) . '%';
            array_push($params, $needle, $needle, $needle);
        }
        if ($filters['failed_attempts'] === 'present') $where[] = 'failed_login_attempts > 0';
        if ($filters['administrative_status'] === 'active') $where[] = "status IN ('active','locked')";
        if ($filters['administrative_status'] === 'inactive') $where[] = "status IN ('inactive','suspended')";
        if ($filters['lock_state'] === 'locked') {
            $where[] = "((locked_until IS NOT NULL AND locked_until > ?) OR (status = 'locked' AND locked_until IS NULL))";
            $params[] = $this->now()->format('Y-m-d H:i:s');
        } elseif ($filters['lock_state'] === 'unlocked') {
            $where[] = "locked_until IS NULL AND status <> 'locked'";
        } elseif ($filters['lock_state'] === 'lock_expired') {
            $where[] = 'locked_until IS NOT NULL AND locked_until <= ?';
            $params[] = $this->now()->format('Y-m-d H:i:s');
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE ' . implode(' AND ', $where));
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($filters['personnel_page'] - 1) * $filters['page_size'];
        $rows = $this->pdo->prepare(
            'SELECT id, full_name, username, email, role_key, status, failed_login_attempts, locked_until
             FROM users WHERE ' . implode(' AND ', $where) . ' ORDER BY role_key, full_name, id
             LIMIT ' . $filters['page_size'] . ' OFFSET ' . $offset
        );
        $rows->execute($params);
        $items = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $state = $this->deriveState($row);
            $items[] = [
                'id' => (int) $row['id'], 'full_name' => (string) $row['full_name'],
                'username' => (string) $row['username'], 'email' => (string) $row['email'],
                'role_key' => (string) $row['role_key'],
                'administrative_state' => $state['administrative_state'],
                'security_state' => $state['security_state'],
                'current_failed_attempts' => max(0, (int) $row['failed_login_attempts']),
                'locked_until' => $row['locked_until'] ?: null,
                'alerts' => $this->alerts($row, $state),
            ];
        }
        $activity = $this->lastSecurityActivities(array_column($items, 'id'));
        foreach ($items as &$item) $item['last_security_activity'] = $activity[$item['id']] ?? null;
        unset($item);
        return ['items' => $items, 'total' => $total,
            'page' => $filters['personnel_page'], 'page_size' => $filters['page_size'],
            'pages' => max(1, (int) ceil($total / $filters['page_size']))];
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function events(array $filters): array
    {
        $users = $this->watchedUsers();
        if ($filters['role'] !== '') $users = array_filter($users, static fn(array $user): bool => $user['role_key'] === $filters['role']);
        if ($filters['target_user'] > 0) $users = isset($users[$filters['target_user']]) ? [$filters['target_user'] => $users[$filters['target_user']]] : [];
        $ids = array_keys($users);
        $pick = static fn(array $aliases): array => array_keys(array_filter($aliases, static fn(array $event): bool =>
            ($filters['event_type'] === '' || $event['type'] === $filters['event_type'])
            && ($filters['result'] === '' || strtolower($event['result']) === $filters['result'])));
        $targeted = $pick(self::EVENT_ALIASES);
        $activity = $pick(self::ACTIVITY_ALIASES);
        $includeOther = in_array($filters['event_type'], ['', self::OTHER_ACTION_TYPE], true) && $filters['result'] === '';
        $where = [];
        $params = [];
        $matches = [];
        if ($ids !== []) {
            $idMarks = implode(',', array_fill(0, count($ids), '?'));
            if ($targeted !== []) {
                $matches[] = '(action IN (' . implode(',', array_fill(0, count($targeted), '?')) . ") AND (entity_id IN ($idMarks) OR ((entity_id IS NULL OR entity_id = 0) AND user_id IN ($idMarks))))";
                array_push($params, ...$targeted, ...$ids, ...$ids);
            }
            if ($activity !== []) {
                $matches[] = '(action IN (' . implode(',', array_fill(0, count($activity), '?')) . ") AND user_id IN ($idMarks))";
                array_push($params, ...$activity, ...$ids);
            }
            if ($includeOther) {
                $known = $this->knownActions();
                $matches[] = '(action NOT IN (' . implode(',', array_fill(0, count($known), '?')) . ") AND user_id IN ($idMarks))";
                array_push($params, ...$known, ...$ids);
            }
        }
        $where[] = $matches === [] ? '1 = 0' : '(' . implode(' OR ', $matches) . ')';
        if ($filters['date_from'] !== '') { $where[] = 'created_at >= ?'; $params[] = $filters['date_from'] . ' 00:00:00'; }
        if ($filters['date_to'] !== '') { $where[] = 'created_at < ?'; $params[] = (new DateTimeImmutable($filters['date_to']))->modify('+1 day')->format('Y-m-d 00:00:00'); }
        $predicate = implode(' AND ', $where);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM activity_logs WHERE ' . $predicate);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($filters['event_page'] - 1) * $filters['page_size'];
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, user_name, role_key, action, module_key, entity_id, detail, before_state, after_state,
                    correlation_id, ip_address, created_at
             FROM activity_logs WHERE ' . $predicate . ' ORDER BY created_at DESC, id DESC LIMIT ' . (int) $filters['page_size'] . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($params);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $action = (string) $row['action'];
            $isTargeted = isset(self::EVENT_ALIASES[$action]);
            $targetId = $isTargeted && !empty($row['entity_id']) ? (int) $row['entity_id'] : (int) ($row['user_id'] ?? 0);
            if (!isset($users[$targetId])) continue;
            $target = $users[$targetId];
            $event = self::EVENT_ALIASES[$action] ?? self::ACTIVITY_ALIASES[$action] ?? [
                'type' => self::OTHER_ACTION_TYPE, 'label' => ucfirst(strtolower(str_replace('_', ' ', $action))),
                'severity' => 'info', 'result' => 'RECORDED',
            ];
            $detail = $isTargeted ? null : self::safeDetail((string) ($row['detail'] ?? ''));
            $after = $this->safeJson((string) ($row['after_state'] ?? ''));
            $revoked = !empty($after['sessions_revoked']);
            $items[] = [
                'id' => (int) $row['id'], 'created_at' => (string) $row['created_at'],
                'event_type' => $event['type'], 'event' => $event['label'],
                'actor' => $row['module_key'] === 'System' ? 'System' : ((string) ($row['user_name'] ?: 'MIS Administrator')),
                'target' => $target['full_name'], 'target_user_id' => $targetId,
                'role_key' => $target['role_key'], 'result' => $event['result'], 'severity' => $event['severity'],
                'detail' => $detail,
                'safe_context' => $detail ?? (($revoked ? 'Existing sessions were revoked.' : $this->safeContext($event['type']))
                    . (is_string($after['reason'] ?? null) ? ' Reason: ' . substr($after['reason'], 0, 80) . '.' : '')),
                'correlation_id' => $this->safeCorrelation($row['correlation_id'] ?? null),
                'ip_address' => smsMaskIp($row['ip_address'] ?? null),
                'sessions_revoked' => $revoked,
            ];
        }
        return ['items' => $items, 'total' => $total,
            'page' => $filters['event_page'], 'page_size' => $filters['page_size'],
            'pages' => max(1, (int) ceil($total / $filters['page_size']))];
    }

    /** Sign-ins that match no account stay outside staff totals. @return array<string,mixed> */
    private function globalAnonymousAttempts(): array
    {
        $since = $this->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM activity_logs WHERE action='login_failed' AND user_id IS NULL AND entity_id IS NULL AND user_name='Unknown' AND created_at >= ?");
        $count->execute([$since]);
        $stmt = $this->pdo->prepare("SELECT id, created_at, ip_address FROM activity_logs WHERE action='login_failed' AND user_id IS NULL AND entity_id IS NULL AND user_name='Unknown' ORDER BY created_at DESC, id DESC LIMIT 10");
        $stmt->execute();
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = ['id' => (int) $row['id'], 'created_at' => (string) $row['created_at'],
                'event' => 'Unknown account login attempt', 'scope' => 'Unknown accounts',
                'ip_address' => smsMaskIp($row['ip_address'] ?? null)];
        }
        return ['scope' => 'Unknown accounts', 'total_24h' => (int) $count->fetchColumn(), 'items' => $items];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function validateFilters(array $input): array
    {
        $allowed = ['role','administrative_status','lock_state','failed_attempts','search','date_from','date_to',
            'event_type','target_user','result','personnel_page','event_page','page_size'];
        foreach (array_keys($input) as $key) if (!in_array((string) $key, $allowed, true)) throw new InvalidArgumentException('Unsupported filter.');
        $role = strtolower(trim((string) ($input['role'] ?? '')));
        if ($role !== '' && !in_array($role, self::MANAGED_ROLES, true)) throw new InvalidArgumentException('Invalid Payment role filter.');
        $admin = strtolower(trim((string) ($input['administrative_status'] ?? '')));
        if (!in_array($admin, ['', 'active', 'inactive'], true)) throw new InvalidArgumentException('Invalid administrative status filter.');
        $lock = strtolower(trim((string) ($input['lock_state'] ?? '')));
        if (!in_array($lock, ['', 'locked', 'unlocked', 'lock_expired'], true)) throw new InvalidArgumentException('Invalid lock-state filter.');
        $failed = strtolower(trim((string) ($input['failed_attempts'] ?? '')));
        if (!in_array($failed, ['', 'present'], true)) throw new InvalidArgumentException('Invalid failed-attempt filter.');
        $result = strtolower(trim((string) ($input['result'] ?? '')));
        if (!in_array($result, ['', 'success', 'denied', 'locked'], true)) throw new InvalidArgumentException('Invalid result filter.');
        $event = strtoupper(trim((string) ($input['event_type'] ?? '')));
        $eventTypes = array_values(array_unique([...array_column(self::EVENT_ALIASES, 'type'), ...array_column(self::ACTIVITY_ALIASES, 'type'), self::OTHER_ACTION_TYPE]));
        if ($event !== '' && !in_array($event, $eventTypes, true)) throw new InvalidArgumentException('Invalid event type filter.');
        $size = $this->positiveInt($input['page_size'] ?? 25, 'page size');
        if (!in_array($size, self::PAGE_SIZES, true)) throw new InvalidArgumentException('Page size must be 25, 50, or 100.');
        $target = (int) ($input['target_user'] ?? 0);
        if ($target < 0) throw new InvalidArgumentException('Invalid target user filter.');
        $dateFrom = $this->date((string) ($input['date_from'] ?? ''));
        $dateTo = $this->date((string) ($input['date_to'] ?? ''));
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) throw new InvalidArgumentException('Date range is invalid.');
        return ['role' => $role, 'administrative_status' => $admin, 'lock_state' => $lock,
            'failed_attempts' => $failed, 'search' => mb_substr(trim((string) ($input['search'] ?? '')), 0, 100),
            'date_from' => $dateFrom, 'date_to' => $dateTo,
            'event_type' => $event, 'target_user' => $target, 'result' => $result,
            'personnel_page' => $this->positiveInt($input['personnel_page'] ?? 1, 'personnel page'),
            'event_page' => $this->positiveInt($input['event_page'] ?? 1, 'event page'), 'page_size' => $size];
    }

    /** @param array<string,mixed> $row @return array{administrative_state:string,security_state:string} */
    private function deriveState(array $row): array
    {
        $status = strtolower((string) ($row['status'] ?? ''));
        $admin = in_array($status, ['inactive', 'suspended'], true) ? 'INACTIVE' : 'ACTIVE';
        $until = trim((string) ($row['locked_until'] ?? ''));
        if ($until !== '') {
            $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $until, $this->now()->getTimezone());
            $security = $time && $time > $this->now() ? 'LOCKED' : 'LOCK_EXPIRED';
        } else {
            $security = $status === 'locked' ? 'LOCKED' : 'UNLOCKED';
        }
        return ['administrative_state' => $admin, 'security_state' => $security];
    }

    /** @return array<int,array{full_name:string,role_key:string}> */
    private function managedUsers(): array
    {
        $rows = $this->pdo->query('SELECT id, full_name, role_key FROM users WHERE role_key IN ' . self::ROLE_SQL)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $result = [];
        foreach ($rows as $row) $result[(int) $row['id']] = ['full_name' => (string) $row['full_name'], 'role_key' => (string) $row['role_key']];
        return $result;
    }

    /** Managed personnel and MIS Admins: whose behavior this page reports. @return array<int,array{full_name:string,role_key:string}> */
    private function watchedUsers(): array
    {
        $rows = $this->pdo->query('SELECT id, full_name, role_key FROM users WHERE role_key IN ' . self::WATCHED_ROLE_SQL . ' ORDER BY full_name, id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $result = [];
        foreach ($rows as $row) $result[(int) $row['id']] = ['full_name' => (string) $row['full_name'], 'role_key' => (string) $row['role_key']];
        return $result;
    }

    /** @return list<array{id:int,full_name:string}> */
    private function personnelOptions(): array
    {
        $options = [];
        foreach ($this->watchedUsers() as $id => $user) $options[] = ['id' => $id, 'full_name' => $user['full_name']];
        return $options;
    }

    /** @return list<string> */
    private function knownActions(): array
    {
        return [...array_keys(self::EVENT_ALIASES), ...array_keys(self::ACTIVITY_ALIASES)];
    }

    /**
     * Behavior from the last 24 hours that a person should review. These are prompts, not verdicts.
     * @return list<array<string,mixed>>
     */
    public function behaviorAlerts(): array
    {
        $since = $this->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'SELECT user_id, action, ip_address, created_at FROM activity_logs
             WHERE created_at >= ? ORDER BY id DESC LIMIT ' . self::ALERT_WINDOW_ROWS
        );
        $stmt->execute([$since]);
        $watched = $this->watchedUsers();
        $people = [];
        $ips = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) ($row['user_id'] ?? 0);
            $action = (string) $row['action'];
            $at = (string) $row['created_at'];
            $ip = filter_var((string) $row['ip_address'], FILTER_VALIDATE_IP) ? (string) $row['ip_address'] : '';
            $failedSignIn = in_array($action, self::FAILED_SIGN_IN_ACTIONS, true);
            if (isset($watched[$id])) {
                $people[$id] ??= ['failed' => 0, 'denied' => 0, 'exports' => 0, 'changes' => 0, 'off_hours' => 0, 'sign_in_ips' => [], 'last' => []];
                $hit = static function (string $field) use (&$people, $id, $at): void {
                    $people[$id][$field]++;
                    $people[$id]['last'][$field] = max($people[$id]['last'][$field] ?? '', $at);
                };
                if ($failedSignIn) $hit('failed');
                if ($action === 'access_denied') $hit('denied');
                if ($action === 'data_export') $hit('exports');
                if (in_array($action, self::SECURITY_CHANGE_ACTIONS, true)) $hit('changes');
                if ($action === 'login' && $ip !== '') $people[$id]['sign_in_ips'][$ip] = true;
                $hour = (int) substr($at, 11, 2);
                if (!$failedSignIn && !in_array($action, ['lockout', 'account_locked'], true)
                    && ($hour < self::OFFICE_HOUR_START || $hour >= self::OFFICE_HOUR_END)) {
                    $hit('off_hours');
                }
            }
            if ($ip !== '' && $failedSignIn) {
                $ips[$ip]['failures'] = ($ips[$ip]['failures'] ?? 0) + 1;
                $ips[$ip]['accounts'][$id > 0 ? $id : 'unknown'] = true;
                $ips[$ip]['last'] = max($ips[$ip]['last'] ?? '', $at);
            }
        }

        $alerts = [];
        $add = static function (string $key, string $severity, string $title, string $detail, string $last, array $filter) use (&$alerts): void {
            $alerts[] = ['key' => $key, 'severity' => $severity, 'title' => $title, 'detail' => $detail, 'last_at' => $last, 'filter' => $filter];
        };
        foreach ($people as $id => $p) {
            $who = $watched[$id]['full_name'];
            if ($p['denied'] >= self::ACCESS_DENIED_ALERT) {
                $add('repeated_access_denied', 'danger', 'Repeated access denied', "$who tried to open pages or records outside their role at least {$p['denied']} times.", $p['last']['denied'], ['target_user' => $id, 'event_type' => 'ACCESS_DENIED']);
            }
            if ($p['failed'] >= self::FAILED_SIGN_IN_ALERT) {
                $add('repeated_failed_sign_ins', 'warning', 'Repeated failed sign-ins', "$who failed to sign in {$p['failed']} times. Confirm it was them.", $p['last']['failed'], ['target_user' => $id, 'event_type' => 'LOGIN_FAILED']);
            }
            if ($p['exports'] >= self::EXPORT_ALERT) {
                $add('bulk_export', 'warning', 'Many data exports', "$who exported data {$p['exports']} times.", $p['last']['exports'], ['target_user' => $id, 'event_type' => 'DATA_EXPORT']);
            }
            if ($p['changes'] > 0) {
                $add('security_change', 'info', 'Security changes to review', "$who made {$p['changes']} change(s) to accounts, permissions, sign-in factors, or integrations.", $p['last']['changes'], ['target_user' => $id]);
            }
            if ($p['off_hours'] > 0) {
                $add('off_hours_activity', 'info', 'Activity outside office hours', "$who was active {$p['off_hours']} time(s) outside 8:00 AM to 6:00 PM.", $p['last']['off_hours'], ['target_user' => $id]);
            }
            if ($this->ipReliable && count($p['sign_in_ips']) >= self::SIGN_IN_IPS_ALERT) {
                $add('many_sign_in_ips', 'warning', 'Sign-ins from many addresses', "$who signed in from " . count($p['sign_in_ips']) . ' different addresses. The account may be shared.', '', ['target_user' => $id, 'event_type' => 'LOGIN_SUCCESS']);
            }
        }
        if ($this->ipReliable) {
            foreach ($ips as $ip => $seen) {
                $accounts = count($seen['accounts']);
                if ($accounts >= self::IP_ACCOUNTS_ALERT || $seen['failures'] >= self::IP_FAILURES_ALERT) {
                    $add('failures_from_one_ip', 'danger', 'Many failed sign-ins from one address', smsMaskIp((string) $ip) . " caused {$seen['failures']} failed sign-ins across $accounts account(s).", (string) $seen['last'], ['event_type' => 'LOGIN_FAILED']);
                }
            }
            foreach ($this->newAddressSignIns($since, $watched) as $signIn) {
                $add('new_sign_in_address', 'info', 'Sign-in from a new address', "{$signIn['name']} signed in from " . smsMaskIp($signIn['ip']) . ', not seen for this account in the last 30 days.', $signIn['at'], ['target_user' => $signIn['id'], 'event_type' => 'LOGIN_SUCCESS']);
            }
        }
        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($alerts, static fn(array $a, array $b): int => [$rank[$a['severity']], $b['last_at']] <=> [$rank[$b['severity']], $a['last_at']]);
        return $alerts;
    }

    /**
     * @param array<int,array{full_name:string,role_key:string}> $watched
     * @return list<array{id:int,name:string,ip:string,at:string}>
     */
    private function newAddressSignIns(string $since, array $watched): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT user_id, ip_address, MIN(created_at) AS first_at FROM activity_logs
             WHERE action = 'login' AND user_id IS NOT NULL AND ip_address IS NOT NULL AND created_at >= ?
             GROUP BY user_id, ip_address"
        );
        $stmt->execute([$this->now()->modify('-30 days')->format('Y-m-d H:i:s')]);
        $byUser = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $byUser[(int) $row['user_id']][] = $row;
        $found = [];
        foreach ($byUser as $id => $rows) {
            if (!isset($watched[$id])) continue;
            $hasHistory = array_filter($rows, static fn(array $row): bool => (string) $row['first_at'] < $since) !== [];
            if (!$hasHistory) continue;
            foreach ($rows as $row) {
                if ((string) $row['first_at'] >= $since && filter_var((string) $row['ip_address'], FILTER_VALIDATE_IP)) {
                    $found[] = ['id' => $id, 'name' => $watched[$id]['full_name'], 'ip' => (string) $row['ip_address'], 'at' => (string) $row['first_at']];
                }
            }
        }
        return $found;
    }

    private function appendOnlyActive(): ?bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return null;
        try {
            $count = $this->pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ('trg_activity_logs_no_update','trg_activity_logs_no_delete')")->fetchColumn();
            return (int) $count === 2;
        } catch (Throwable) {
            return null;
        }
    }

    /** Logged text as staff should read it: no secrets and no full IP addresses. */
    public static function safeDetail(string $text): string
    {
        $text = (string) preg_replace('/\b(?:sk|whsec|rk)_[A-Za-z0-9_]{6,}|\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{20,}/', '[hidden]', $text);
        return (string) preg_replace('/\b(\d{1,3}\.\d{1,3})\.\d{1,3}\.\d{1,3}\b/', '$1.*.*', $text);
    }

    private function recentSessionRevocations(): int
    {
        $since = $this->now()->modify('-30 days')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare("SELECT entity_id, after_state FROM activity_logs WHERE module_key='payment' AND entity_type='payment_user' AND action IN ('PAYMENT_USER_ROLE_CHANGED','PAYMENT_USER_DEACTIVATED','PAYMENT_USER_PASSWORD_RESET') AND created_at>=? ORDER BY created_at DESC, id DESC LIMIT 1000");
        $stmt->execute([$since]);
        $managed = $this->managedUsers();
        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!isset($managed[(int) ($row['entity_id'] ?? 0)])) continue;
            if (!empty($this->safeJson((string) ($row['after_state'] ?? ''))['sessions_revoked'])) $count++;
        }
        if ($managed !== []) {
            $marks = implode(',', array_fill(0, count($managed), '?'));
            $system = $this->pdo->prepare("SELECT COUNT(*) FROM activity_logs WHERE action='session_revoked' AND created_at>=? AND user_id IN ($marks)");
            $system->execute(array_merge([$since], array_keys($managed)));
            $count += (int) $system->fetchColumn();
        }
        return $count;
    }

    /** @param list<int> $userIds @return array<int,string> */
    private function lastSecurityActivities(array $userIds): array
    {
        if ($userIds === []) return [];
        $actions = array_keys(self::EVENT_ALIASES);
        $actionMarks = implode(',', array_fill(0, count($actions), '?'));
        $idMarks = implode(',', array_fill(0, count($userIds), '?'));
        $target = "CASE WHEN action IN ($actionMarks) AND entity_id IS NOT NULL AND entity_id <> 0 THEN entity_id ELSE user_id END";
        $stmt = $this->pdo->prepare("SELECT $target AS target_user_id, MAX(created_at) AS last_activity FROM activity_logs WHERE (action IN ($actionMarks) AND (entity_id IN ($idMarks) OR ((entity_id IS NULL OR entity_id = 0) AND user_id IN ($idMarks)))) OR (action NOT IN ($actionMarks) AND user_id IN ($idMarks)) GROUP BY target_user_id");
        $stmt->execute(array_merge($actions, $actions, $userIds, $userIds, $actions, $userIds));
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $result[(int) $row['target_user_id']] = (string) $row['last_activity'];
        return $result;
    }

    /** @param array<string,mixed> $row @param array<string,string> $state @return list<array<string,string>> */
    private function alerts(array $row, array $state): array
    {
        $alerts = [];
        if ($state['security_state'] === 'LOCKED') $alerts[] = ['level' => 'warning', 'label' => 'Account Locked'];
        if ((int) ($row['failed_login_attempts'] ?? 0) > 0) $alerts[] = ['level' => 'warning', 'label' => 'Elevated Failed Attempts'];
        if ($state['administrative_state'] === 'INACTIVE') $alerts[] = ['level' => 'info', 'label' => 'Account Disabled'];
        return $alerts;
    }

    private function safeContext(string $type): string
    {
        return match ($type) {
            'LOGIN_FAILED' => 'A persisted sign-in attempt was denied.',
            'LOGIN_SUCCESS' => 'The account completed sign-in.',
            'LOGIN_2FA_FAILED' => 'A second-factor code was rejected before sign-in completed.',
            'UNKNOWN_LOGIN_ATTEMPT' => 'A sign-in attempt used an account identifier that does not match a known account; the submitted identifier is not stored here.',
            'ACCOUNT_LOCKED' => 'Sign-in was blocked after repeated failures.',
            'SESSION_REVOKED' => 'The session ended because the account status or role changed.',
            'PASSWORD_RESET_REQUESTED' => 'A password reset was requested.',
            'AUTHENTICATOR_ENABLED' => 'Authenticator sign-in was turned on for the account.',
            'AUTHENTICATOR_DISABLED' => 'Authenticator sign-in was turned off for the account.',
            'PAYMENT_USER_CREATED' => 'A Payment personnel account was created.',
            'PAYMENT_USER_UPDATED' => 'A Payment personnel profile was updated.',
            'LOGOUT' => 'The signed-in user ended the session.',
            'PASSWORD_CHANGED' => 'The signed-in user changed their password.',
            'PASSWORD_RESET' => 'A password reset was completed or administered.',
            'PASSKEY_ADDED' => 'A passkey was added to the account.',
            'PASSKEY_REMOVED' => 'A passkey was removed from the account.',
            'PAYMENT_USER_UNLOCKED' => 'Authentication lock state was cleared.',
            'PAYMENT_USER_PASSWORD_RESET' => 'A temporary password was issued; existing sessions were revoked.',
            'PAYMENT_USER_DEACTIVATED' => 'Administrative access was disabled.',
            'PAYMENT_USER_ROLE_CHANGED' => 'Payment role changed; existing sessions were revoked.',
            default => 'Payment personnel security administration event.',
        };
    }

    /** @return array<string,mixed> */
    private function safeJson(string $json): array
    {
        if ($json === '') return [];
        try { $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR); return is_array($value) ? $value : []; }
        catch (Throwable) { return []; }
    }

    private function safeCorrelation(mixed $value): ?string
    {
        $value = trim((string) $value);
        return preg_match('/^[0-9a-f-]{36}$/i', $value) ? $value : null;
    }

    private function positiveInt(mixed $value, string $field): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($number === false) throw new InvalidArgumentException("Invalid {$field}.");
        return (int) $number;
    }

    private function date(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Invalid date filter.');
        return $value;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock ?? new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    }
}
