<?php
declare(strict_types=1);

/** Read-only view of the audit trail: what each person did, and which behavior needs review. */
final class PaymentStaffActivityService
{
    public const PAGE_SIZES = [25, 50, 100];
    public const STAFF_ROLES = ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'];
    public const ROLES = [...self::STAFF_ROLES, 'student'];
    public const CATEGORIES = ['sign_in', 'access', 'export', 'personnel', 'integration', 'financial', 'other'];
    public const EXPORT_LIMIT = 10000;
    public const MAX_RANGE_DAYS = 92;
    public const DEFAULT_RANGE_DAYS = 7;

    public const FAILED_SIGN_IN_ALERT = 5;
    public const IP_ACCOUNTS_ALERT = 3;
    public const IP_FAILURES_ALERT = 20;
    public const ACCESS_DENIED_ALERT = 5;
    public const EXPORT_ALERT = 10;
    public const SIGN_IN_IPS_ALERT = 3;
    public const OFFICE_HOUR_START = 6;
    public const OFFICE_HOUR_END = 21;

    private const ALERT_WINDOW_ROWS = 20000;
    private const FAILED_SIGN_IN_ACTIONS = ['login_failed', 'login_2fa_failed'];
    private const PRIVILEGED_ACTIONS = [
        'PAYMENT_USER_CREATED', 'PAYMENT_USER_ROLE_CHANGED', 'PAYMENT_USER_ACTIVATED', 'PAYMENT_USER_DEACTIVATED',
        'PAYMENT_USER_UNLOCKED', 'PAYMENT_USER_PASSWORD_RESET', 'PAYMENT_ROLE_PERMISSIONS_UPDATED',
        'PAYMONGO_CREDENTIAL_ACCESSED', 'OCR_CONFIGURATION_UPDATED', 'PAYMENT_FEE_POLICY_UPDATED',
        'authenticator_disabled', 'PASSKEY_REMOVED',
    ];
    private const LABELS = [
        'login' => 'Signed in', 'login_failed' => 'Sign-in failed', 'login_2fa_failed' => 'Second-factor failed',
        'lockout' => 'Account locked', 'account_locked' => 'Sign-in blocked', 'logout' => 'Signed out',
        'session_revoked' => 'Session ended by the system', 'password_change' => 'Password changed',
        'password_reset' => 'Password reset', 'password_reset_request' => 'Password reset requested',
        'access_denied' => 'Access denied', 'csrf_failed' => 'Request rejected (security token)',
        'data_export' => 'Data exported', 'receipt_viewed' => 'Receipt evidence opened',
        'authenticator_enabled' => 'Authenticator enabled', 'authenticator_disabled' => 'Authenticator disabled',
        'online_payment_created' => 'Online payment started', 'online_payment_cancelled' => 'Online payment cancelled',
    ];
    private const SENSITIVE_KEY = '/pass(word|code|wd)?|pwd|secret|token|otp|hash|api_?key|private_?key|credential|authorization|cookie|sessid|session_?id|whsec|signature/i';

    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $ipReliable = false,
        private readonly ?PDO $paymentPdo = null,
        private readonly ?DateTimeImmutable $clock = null
    ) {
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function load(array $filters): array
    {
        $filters = $this->validateFilters($filters);
        $alerts = $this->alerts();
        $events = $this->events($filters);
        $staff = $this->staffSummary($filters);
        return [
            'summary' => [
                'alerts' => count($alerts),
                'alerts_high' => count(array_filter($alerts, static fn(array $a): bool => $a['severity'] === 'danger')),
                'events' => $events['total'],
                'active_staff' => count(array_filter($staff, static fn(array $s): bool => $s['total'] > 0)),
                'staff' => count($staff),
                'denied' => array_sum(array_column($staff, 'denied')),
            ],
            'alerts' => $alerts,
            'staff' => $staff,
            'events' => $events,
            'actions' => $this->actionOptions($filters),
            'filters' => $filters,
            'meta' => [
                'ip_reliable' => $this->ipReliable,
                'append_only' => $this->appendOnlyActive(),
                'undelivered_audit_events' => $this->undeliveredAuditEvents(),
                'office_hours' => ['start' => self::OFFICE_HOUR_START, 'end' => self::OFFICE_HOUR_END],
            ],
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function validateFilters(array $input): array
    {
        $allowed = ['date_from', 'date_to', 'actor', 'role', 'category', 'action', 'ip', 'search', 'page', 'page_size'];
        foreach (array_keys($input) as $key) {
            if (!in_array((string) $key, $allowed, true)) throw new InvalidArgumentException('Unsupported filter.');
        }
        $from = $this->date((string) ($input['date_from'] ?? ''));
        $to = $this->date((string) ($input['date_to'] ?? ''));
        $today = $this->now()->setTime(0, 0);
        if ($to === '') $to = $today->format('Y-m-d');
        if ($from === '') $from = (new DateTimeImmutable($to))->modify('-' . (self::DEFAULT_RANGE_DAYS - 1) . ' days')->format('Y-m-d');
        if ($from > $to) throw new InvalidArgumentException('Date range is invalid.');
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('Choose a date range of ' . self::MAX_RANGE_DAYS . ' days or less.');
        }
        $role = strtolower(trim((string) ($input['role'] ?? '')));
        if ($role !== '' && !in_array($role, self::ROLES, true)) throw new InvalidArgumentException('Invalid role filter.');
        $category = strtolower(trim((string) ($input['category'] ?? '')));
        if ($category !== '' && !in_array($category, self::CATEGORIES, true)) throw new InvalidArgumentException('Invalid category filter.');
        $action = trim((string) ($input['action'] ?? ''));
        if ($action !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $action)) throw new InvalidArgumentException('Invalid action filter.');
        $ip = trim((string) ($input['ip'] ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false) throw new InvalidArgumentException('Invalid IP address filter.');
        $size = $this->positiveInt($input['page_size'] ?? 25, 'page size');
        if (!in_array($size, self::PAGE_SIZES, true)) throw new InvalidArgumentException('Page size must be 25, 50, or 100.');
        $actor = (int) ($input['actor'] ?? 0);
        if ($actor < 0) throw new InvalidArgumentException('Invalid staff filter.');
        return ['date_from' => $from, 'date_to' => $to, 'actor' => $actor, 'role' => $role, 'category' => $category,
            'action' => $action, 'ip' => $ip, 'search' => mb_substr(trim((string) ($input['search'] ?? '')), 0, 100),
            'page' => $this->positiveInt($input['page'] ?? 1, 'page'), 'page_size' => $size];
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function events(array $filters): array
    {
        [$predicate, $params] = $this->predicate($filters);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM activity_logs WHERE ' . $predicate);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $offset = ($filters['page'] - 1) * $filters['page_size'];
        $stmt = $this->pdo->prepare($this->selectEvents($predicate) . ' LIMIT ' . (int) $filters['page_size'] . ' OFFSET ' . (int) $offset);
        $stmt->execute($params);
        return ['items' => array_map(fn(array $row): array => $this->present($row), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []),
            'total' => $total, 'page' => $filters['page'], 'page_size' => $filters['page_size'],
            'pages' => max(1, (int) ceil($total / $filters['page_size']))];
    }

    /** @param array<string,mixed> $filters @return list<list<string>> CSV rows, header first, safe to open in a spreadsheet. */
    public function exportRows(array $filters): array
    {
        [$predicate, $params] = $this->predicate($filters);
        $stmt = $this->pdo->prepare($this->selectEvents($predicate) . ' LIMIT ' . self::EXPORT_LIMIT);
        $stmt->execute($params);
        $rows = [['Date and time (UTC+8)', 'Person', 'Role', 'Category', 'Event', 'Outcome', 'Detail', 'Record', 'IP address', 'Reference']];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $event = $this->present($row);
            $rows[] = array_map([self::class, 'csvCell'], [
                $event['created_at'], $event['actor'], (string) $event['role_key'], $event['category'], $event['event'],
                $event['outcome'], $event['detail'], $event['entity'], (string) $event['ip_address'], (string) $event['correlation_id'],
            ]);
        }
        return $rows;
    }

    /** Behavior from the last 24 hours that a person should review. These are prompts, not verdicts. @return list<array<string,mixed>> */
    public function alerts(): array
    {
        $since = $this->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'SELECT user_id, user_name, role_key, action, ip_address, created_at FROM activity_logs
             WHERE created_at >= ? ORDER BY id DESC LIMIT ' . self::ALERT_WINDOW_ROWS
        );
        $stmt->execute([$since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $people = [];
        $ips = [];
        foreach ($rows as $row) {
            $ip = filter_var((string) $row['ip_address'], FILTER_VALIDATE_IP) ? (string) $row['ip_address'] : '';
            $id = (int) ($row['user_id'] ?? 0);
            $action = (string) $row['action'];
            $at = (string) $row['created_at'];
            if ($id > 0) {
                $person = &$people[$id];
                $person ??= ['name' => (string) ($row['user_name'] ?: 'User #' . $id), 'role' => (string) $row['role_key'],
                    'failed' => 0, 'denied' => 0, 'exports' => 0, 'off_hours' => 0, 'privileged' => 0, 'sign_in_ips' => [], 'last' => []];
                $hour = (int) substr($at, 11, 2);
                if (in_array($action, self::FAILED_SIGN_IN_ACTIONS, true)) $this->bump($person, 'failed', $at);
                if ($action === 'access_denied') $this->bump($person, 'denied', $at);
                if ($action === 'data_export') $this->bump($person, 'exports', $at);
                if (in_array($action, self::PRIVILEGED_ACTIONS, true)) $this->bump($person, 'privileged', $at);
                if ($action === 'login' && $ip !== '') $person['sign_in_ips'][$ip] = true;
                if (!in_array($action, [...self::FAILED_SIGN_IN_ACTIONS, 'lockout', 'account_locked'], true)
                    && in_array($person['role'], self::STAFF_ROLES, true)
                    && ($hour < self::OFFICE_HOUR_START || $hour >= self::OFFICE_HOUR_END)) {
                    $this->bump($person, 'off_hours', $at);
                }
                unset($person);
            }
            if ($ip !== '' && in_array($action, self::FAILED_SIGN_IN_ACTIONS, true)) {
                $ips[$ip]['failures'] = ($ips[$ip]['failures'] ?? 0) + 1;
                $ips[$ip]['accounts'][$id > 0 ? $id : 'unknown'] = true;
                $ips[$ip]['last'] = max($ips[$ip]['last'] ?? '', $at);
            }
        }

        $alerts = [];
        $add = static function (string $key, string $severity, string $title, string $detail, int $count, string $last, array $filter) use (&$alerts): void {
            $alerts[] = ['key' => $key, 'severity' => $severity, 'title' => $title, 'detail' => $detail,
                'count' => $count, 'last_at' => $last, 'filter' => $filter];
        };
        foreach ($people as $id => $p) {
            $who = $p['name'];
            if ($p['failed'] >= self::FAILED_SIGN_IN_ALERT) {
                $add('repeated_failed_sign_ins', 'warning', 'Repeated failed sign-ins', "$who failed to sign in {$p['failed']} times. Confirm it was them.", $p['failed'], $p['last']['failed'], ['actor' => $id, 'category' => 'sign_in']);
            }
            if ($p['denied'] >= self::ACCESS_DENIED_ALERT) {
                $add('repeated_access_denied', 'danger', 'Repeated access denied', "$who tried to open pages or records outside their role at least {$p['denied']} times.", $p['denied'], $p['last']['denied'], ['actor' => $id, 'category' => 'access']);
            }
            if ($p['exports'] >= self::EXPORT_ALERT) {
                $add('bulk_export', 'warning', 'Many data exports', "$who exported data {$p['exports']} times.", $p['exports'], $p['last']['exports'], ['actor' => $id, 'category' => 'export']);
            }
            if ($p['privileged'] > 0) {
                $add('privileged_change', 'info', 'Security changes to review', "$who made {$p['privileged']} change(s) to accounts, permissions, sign-in factors, or integrations.", $p['privileged'], $p['last']['privileged'], ['actor' => $id]);
            }
            if ($p['off_hours'] > 0) {
                $add('off_hours_activity', 'info', 'Activity outside office hours', "$who was active {$p['off_hours']} time(s) outside " . self::OFFICE_HOUR_START . ':00–' . self::OFFICE_HOUR_END . ':00.', $p['off_hours'], $p['last']['off_hours'], ['actor' => $id]);
            }
            if ($this->ipReliable && count($p['sign_in_ips']) >= self::SIGN_IN_IPS_ALERT) {
                $add('many_sign_in_ips', 'warning', 'Sign-ins from many addresses', "$who signed in from " . count($p['sign_in_ips']) . ' different IP addresses. The account may be shared.', count($p['sign_in_ips']), '', ['actor' => $id, 'action' => 'login']);
            }
        }
        if ($this->ipReliable) {
            foreach ($ips as $ip => $seen) {
                $accounts = count($seen['accounts']);
                if ($accounts >= self::IP_ACCOUNTS_ALERT || $seen['failures'] >= self::IP_FAILURES_ALERT) {
                    $add('failures_from_one_ip', 'danger', 'Many failed sign-ins from one address', "$ip caused {$seen['failures']} failed sign-ins across $accounts account(s).", (int) $seen['failures'], (string) $seen['last'], ['ip' => (string) $ip, 'category' => 'sign_in']);
                }
            }
            foreach ($this->newAddressSignIns($since) as $signIn) {
                $add('new_sign_in_address', 'info', 'Sign-in from a new address', "{$signIn['name']} signed in from {$signIn['ip']}, not seen for this account in the last 30 days.", 1, $signIn['at'], ['actor' => $signIn['id'], 'ip' => $signIn['ip']]);
            }
        }
        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($alerts, static fn(array $a, array $b): int => [$rank[$a['severity']], $b['last_at']] <=> [$rank[$b['severity']], $a['last_at']]);
        return $alerts;
    }

    /** One row per staff account, including staff with no activity in the range. @param array<string,mixed> $filters @return list<array<string,mixed>> */
    public function staffSummary(array $filters): array
    {
        $marks = implode(',', array_fill(0, count(self::STAFF_ROLES), '?'));
        $users = $this->pdo->prepare("SELECT id, full_name, username, role_key, status FROM users WHERE role_key IN ($marks) ORDER BY role_key, full_name, id");
        $users->execute(self::STAFF_ROLES);
        $staff = [];
        foreach ($users->fetchAll(PDO::FETCH_ASSOC) ?: [] as $user) {
            $staff[(int) $user['id']] = ['id' => (int) $user['id'], 'full_name' => (string) $user['full_name'],
                'username' => (string) $user['username'], 'role_key' => (string) $user['role_key'], 'status' => (string) $user['status'],
                'sign_ins' => 0, 'failed' => 0, 'financial' => 0, 'exports' => 0, 'denied' => 0, 'total' => 0, 'last_at' => null];
        }
        $stmt = $this->pdo->prepare(
            'SELECT user_id, action, COUNT(*) AS event_count, MAX(created_at) AS last_at FROM activity_logs
             WHERE user_id IS NOT NULL AND created_at >= ? AND created_at < ? GROUP BY user_id, action'
        );
        $stmt->execute($this->range($filters));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int) $row['user_id'];
            if (!isset($staff[$id])) continue;
            $action = (string) $row['action'];
            $number = (int) $row['event_count'];
            $staff[$id]['total'] += $number;
            if ($action === 'login') $staff[$id]['sign_ins'] += $number;
            if (in_array($action, self::FAILED_SIGN_IN_ACTIONS, true)) $staff[$id]['failed'] += $number;
            if ($action === 'data_export') $staff[$id]['exports'] += $number;
            if ($action === 'access_denied') $staff[$id]['denied'] += $number;
            if (self::category($action) === 'financial') $staff[$id]['financial'] += $number;
            $staff[$id]['last_at'] = max((string) $staff[$id]['last_at'], (string) $row['last_at']);
        }
        return array_values($staff);
    }

    public static function category(string $action): string
    {
        if (in_array($action, ['login', 'login_failed', 'login_2fa_failed', 'lockout', 'account_locked', 'logout', 'session_revoked', 'password_change', 'password_reset', 'password_reset_request', 'PASSKEY_ADDED', 'PASSKEY_REMOVED', 'authenticator_enabled', 'authenticator_disabled'], true)) return 'sign_in';
        if (in_array($action, ['access_denied', 'csrf_failed'], true)) return 'access';
        if ($action === 'data_export') return 'export';
        if (str_starts_with($action, 'PAYMENT_USER_') || str_starts_with($action, 'accounting_user_') || $action === 'PAYMENT_ROLE_PERMISSIONS_UPDATED') return 'personnel';
        if (preg_match('/^(PAYMONGO_(CREDENTIAL|CONNECTION)|OCR_)/', $action)) return 'integration';
        if (preg_match('/payment|concern|receipt|scholarship|statement|managed_|billing|assessment|^fee_|FEE_POLICY|^PAYMONGO_LIVE|_price$|_item$|applicability|book_details|update_variant|school_sale/i', $action)) return 'financial';
        return 'other';
    }

    /** Keeps a spreadsheet from running a logged value as a formula. */
    public static function csvCell(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /** @param mixed $value @return mixed */
    public static function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[$key] = is_string($key) && preg_match(self::SENSITIVE_KEY, $key) ? '[hidden]' : self::redact($item);
            }
            return $clean;
        }
        return is_string($value) ? self::redactText($value) : $value;
    }

    public static function redactText(string $text): string
    {
        return (string) preg_replace('/\b(?:sk|whsec|rk)_[A-Za-z0-9_]{6,}|\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{20,}/', '[hidden]', $text);
    }

    /** @param array<string,mixed> $person */
    private function bump(array &$person, string $field, string $at): void
    {
        $person[$field]++;
        $person['last'][$field] = max($person['last'][$field] ?? '', $at);
    }

    /** @return list<array{id:int,name:string,ip:string,at:string}> */
    private function newAddressSignIns(string $since): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT user_id, MAX(user_name) AS user_name, ip_address, MIN(created_at) AS first_at FROM activity_logs
             WHERE action = 'login' AND user_id IS NOT NULL AND ip_address IS NOT NULL AND created_at >= ?
             GROUP BY user_id, ip_address"
        );
        $stmt->execute([$this->now()->modify('-30 days')->format('Y-m-d H:i:s')]);
        $byUser = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $byUser[(int) $row['user_id']][] = $row;
        $found = [];
        foreach ($byUser as $id => $rows) {
            $hasHistory = array_filter($rows, static fn(array $row): bool => (string) $row['first_at'] < $since) !== [];
            if (!$hasHistory) continue;
            foreach ($rows as $row) {
                if ((string) $row['first_at'] >= $since && filter_var((string) $row['ip_address'], FILTER_VALIDATE_IP)) {
                    $found[] = ['id' => $id, 'name' => (string) ($row['user_name'] ?: 'User #' . $id), 'ip' => (string) $row['ip_address'], 'at' => (string) $row['first_at']];
                }
            }
        }
        return $found;
    }

    /** @param array<string,mixed> $filters @return list<array{action:string,label:string,category:string}> */
    private function actionOptions(array $filters): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT action FROM activity_logs WHERE created_at >= ? AND created_at < ? ORDER BY action');
        $stmt->execute($this->range($filters));
        $options = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $action) {
            $options[] = ['action' => (string) $action, 'label' => self::label((string) $action), 'category' => self::category((string) $action)];
        }
        return $options;
    }

    /** @param array<string,mixed> $filters @return array{0:string,1:list<mixed>} */
    private function predicate(array $filters): array
    {
        [$from, $to] = $this->range($filters);
        $where = ['created_at >= ?', 'created_at < ?'];
        $params = [$from, $to];
        if ($filters['actor'] > 0) { $where[] = 'user_id = ?'; $params[] = $filters['actor']; }
        if ($filters['role'] !== '') { $where[] = 'role_key = ?'; $params[] = $filters['role']; }
        if ($filters['action'] !== '') { $where[] = 'action = ?'; $params[] = $filters['action']; }
        if ($filters['ip'] !== '') { $where[] = 'ip_address = ?'; $params[] = $filters['ip']; }
        if ($filters['search'] !== '') {
            $needle = '%' . strtr($filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(detail LIKE ? ESCAPE '!' OR user_name LIKE ? ESCAPE '!')";
            array_push($params, $needle, $needle);
        }
        if ($filters['category'] !== '') {
            $distinct = $this->pdo->prepare('SELECT DISTINCT action FROM activity_logs WHERE created_at >= ? AND created_at < ?');
            $distinct->execute([$from, $to]);
            $actions = array_values(array_filter($distinct->fetchAll(PDO::FETCH_COLUMN) ?: [],
                static fn($action): bool => self::category((string) $action) === $filters['category']));
            if ($actions === []) {
                $where[] = '1 = 0';
            } else {
                $where[] = 'action IN (' . implode(',', array_fill(0, count($actions), '?')) . ')';
                array_push($params, ...$actions);
            }
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string,mixed> $filters @return array{0:string,1:string} */
    private function range(array $filters): array
    {
        return [$filters['date_from'] . ' 00:00:00', (new DateTimeImmutable($filters['date_to']))->modify('+1 day')->format('Y-m-d 00:00:00')];
    }

    private function selectEvents(string $predicate): string
    {
        return 'SELECT id, user_id, user_name, role_key, action, module_key, entity_type, entity_id, detail, before_state,
                       after_state, correlation_id, ip_address, user_agent, created_at
                FROM activity_logs WHERE ' . $predicate . ' ORDER BY created_at DESC, id DESC';
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function present(array $row): array
    {
        $action = (string) $row['action'];
        $failed = in_array($action, [...self::FAILED_SIGN_IN_ACTIONS, 'lockout', 'account_locked', 'access_denied', 'csrf_failed'], true)
            || str_ends_with($action, '_failed');
        $entity = trim((string) ($row['entity_type'] ?? '') . (!empty($row['entity_id']) ? ' #' . (int) $row['entity_id'] : ''));
        $correlation = trim((string) ($row['correlation_id'] ?? ''));
        return [
            'id' => (int) $row['id'], 'created_at' => (string) $row['created_at'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'actor' => (string) ($row['user_name'] ?: 'Unknown'), 'role_key' => $row['role_key'] ?: null,
            'action' => $action, 'event' => self::label($action), 'category' => self::category($action),
            'outcome' => $failed ? 'Denied' : 'Recorded', 'severity' => $failed ? 'warning' : 'info',
            'module' => (string) ($row['module_key'] ?? ''), 'entity' => $entity,
            'detail' => self::redactText((string) $row['detail']),
            'before' => $this->stateFor($row['before_state'] ?? null), 'after' => $this->stateFor($row['after_state'] ?? null),
            'correlation_id' => preg_match('/^[0-9a-f-]{36}$/i', $correlation) ? $correlation : null,
            'ip_address' => filter_var((string) $row['ip_address'], FILTER_VALIDATE_IP) ? (string) $row['ip_address'] : null,
            'user_agent' => self::redactText(substr((string) ($row['user_agent'] ?? ''), 0, 255)),
        ];
    }

    private static function label(string $action): string
    {
        return self::LABELS[$action] ?? ucfirst(strtolower(str_replace('_', ' ', $action)));
    }

    /** @return array<mixed>|null */
    private function stateFor(mixed $json): ?array
    {
        if (!is_string($json) || $json === '') return null;
        try {
            $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
        return is_array($value) ? self::redact($value) : null;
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

    private function undeliveredAuditEvents(): ?int
    {
        if ($this->paymentPdo === null) return null;
        try {
            return (int) $this->paymentPdo->query("SELECT COUNT(*) FROM payment_audit_outbox WHERE delivery_status <> 'Delivered'")->fetchColumn();
        } catch (Throwable) {
            return null;
        }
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
