<?php

declare(strict_types=1);

/*
 * S0-2b2a strict parity compare (review S2A-2) for tests/payment-cashier-walkin-ledger-mariadb-regression.php --compare.
 *
 * Only two kinds of difference between the old record (6fe5506 code) and the new record are allowed:
 *   (1) a new stored-selection row ('selections'; the old code stores none);
 *   (2) an enrollment-priority scenario that the old code posted and the new code refuses with the enrollment minimum.
 * The state is NEVER accepted in bulk. For every type-(2) scenario, exactly its own posting is taken out of the old
 * state: its payment row, its allocations, its claim and its OR number, and its allocations are added back to the
 * billing and item balances (item status as the before_billing_items_update trigger sets it; billing status as
 * PaymentAllocationService::updateBillingSummary() sets it, with no discount in these fixtures). What is left must equal
 * the new state exactly, part by part; any leftover difference is unmapped and fails. A later scenario that behaves
 * differently because an earlier posting is missing is a scenario difference of its own, not type (2), so it fails too.
 *
 * Payment labels (P1, P2, ...) and receipt offsets (OR+0, OR+1, ...) are numbered in posting order, so one missing
 * posting renumbers every later one. Both records are therefore normalized first: each label and offset is replaced by
 * the scenario that created it ('@<scenario id>'), and a replay keeps the name of the scenario it replays.
 */

require_once ROOT_PATH . '/modules/payment/includes/ledger/PaymentLedgerPosting.php';   // LedgerMoney (centavos, no float)

/** @param array<string,mixed>|null $scenario */
function s02bParityRefusedByMinimum(?array $scenario): bool
{
    return is_array($scenario) && ($scenario['ok'] ?? true) === false
        && str_starts_with((string) ($scenario['message'] ?? ''), 'Enrollment payment must be');
}

/** Replaces payment labels and receipt offsets with the id of the scenario that created them. */
function s02bParityNormalize(array $record): array
{
    $label = [];
    $receipt = [];
    foreach ($record['scenarios'] ?? [] as $name => $out) {
        if (($out['ok'] ?? false) === true && ($out['replay'] ?? false) === false) {
            if (isset($out['payment'])) $label[$out['payment']] ??= '@' . $name;
            if (isset($out['receipt'])) $receipt[$out['receipt']] ??= '@' . $name;
        }
    }
    $l = static fn(mixed $v): mixed => is_string($v) && isset($label[$v]) ? $label[$v] : $v;
    $r = static fn(mixed $v): mixed => is_string($v) && isset($receipt[$v]) ? $receipt[$v] : $v;
    foreach ($record['scenarios'] ?? [] as $name => $out) {
        if (array_key_exists('payment', $out)) $out['payment'] = $l($out['payment']);
        if (array_key_exists('receipt', $out)) $out['receipt'] = $r($out['receipt']);
        $record['scenarios'][$name] = $out;
    }
    $payments = [];
    foreach ($record['state']['payments'] ?? [] as $key => $row) {
        foreach (['reference_number', 'receipt_number'] as $field) {
            if (array_key_exists($field, $row)) $row[$field] = $r($row[$field]);
        }
        $payments[$l($key)] = $row;
    }
    ksort($payments);
    $record['state']['payments'] = $payments;
    $record['state']['allocations'] = array_map(static fn(array $a): array => [$l($a[0]), $a[1], $a[2]], $record['state']['allocations'] ?? []);
    $record['state']['claims'] = array_map(static function (array $c) use ($l): array {
        $c[2] = $l($c[2] ?? null);
        return $c;
    }, $record['state']['claims'] ?? []);
    $selections = [];
    foreach ($record['selections'] ?? [] as $key => $sel) $selections[$l($key)] = $sel;
    ksort($selections);
    $record['selections'] = $selections;
    return $record;
}

/** Adds one removed allocation back to the item and billing balances of a normalized state. */
function s02bParityAddBack(array &$state, string $itemLabel, string $amount): bool
{
    $amountCents = LedgerMoney::storedToCentavos($amount);
    foreach ($state['billing'] as $billingLabel => $billing) {
        if (!isset($billing['items'][$itemLabel])) continue;
        [$itemAmount, $paid, $remaining] = $billing['items'][$itemLabel];
        $paidCents = LedgerMoney::storedToCentavos($paid) - $amountCents;
        $remainingCents = LedgerMoney::storedToCentavos($remaining) + $amountCents;
        if ($paidCents < 0) return false;
        // before_billing_items_update: remaining <= 0 -> Paid; paid > 0 -> Partial; otherwise Unpaid
        $status = $remainingCents <= 0 ? 'Paid' : ($paidCents > 0 ? 'Partial' : 'Unpaid');
        $state['billing'][$billingLabel]['items'][$itemLabel] = [$itemAmount, LedgerMoney::fromCentavos($paidCents), LedgerMoney::fromCentavos($remainingCents), $status];
        $balanceCents = LedgerMoney::storedToCentavos($billing['remaining_balance']) + $amountCents;
        $totalCents = LedgerMoney::storedToCentavos($billing['total_amount']);
        // updateBillingSummary (no discount in these fixtures): 0 -> Paid; below the total -> Partial; otherwise Unpaid
        $state['billing'][$billingLabel]['remaining_balance'] = LedgerMoney::fromCentavos($balanceCents);
        $state['billing'][$billingLabel]['billing_status'] = $balanceCents === 0 ? 'Paid' : ($balanceCents < $totalCents ? 'Partial' : 'Unpaid');
        return true;
    }
    return false;
}

/**
 * @return array{unmapped:int,type1:int,type2:list<string>,lines:list<string>}
 */
function s02bStrictParityCompare(array $oldRecord, array $newRecord): array
{
    $old = s02bParityNormalize($oldRecord);
    $new = s02bParityNormalize($newRecord);
    $lines = [];
    $unmapped = 0;
    $type2 = [];
    $json = static fn(mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE);

    // Scenarios
    foreach (array_unique(array_merge(array_keys($old['scenarios'] ?? []), array_keys($new['scenarios'] ?? []))) as $name) {
        $was = $old['scenarios'][$name] ?? null;
        $now = $new['scenarios'][$name] ?? null;
        if ($json($was) === $json($now)) continue;
        if (($was['ok'] ?? false) === true && ($was['replay'] ?? true) === false && ($was['payment_context'] ?? '') === 'ENROLLMENT_PRIORITY'
            && s02bParityRefusedByMinimum($now) && ($now['or_used'] ?? null) === 0) {
            $type2[] = (string) $name;
            $lines[] = "ALLOWED (2) $name: posted by the old code, refused now: " . $json($now['message']);
            continue;
        }
        $unmapped++;
        $lines[] = "DIFF scenario $name:\n    old " . $json($was) . "\n    new " . $json($now);
    }

    // State: take exactly the type-(2) postings out of the old state, then require equality part by part.
    $state = $old['state'] ?? [];
    foreach ($type2 as $name) {
        $p = '@' . $name;
        if (!isset($state['payments'][$p])) {
            $unmapped++;
            $lines[] = "DIFF (2) $name: the old state has no posting for this scenario";
            continue;
        }
        unset($state['payments'][$p]);
        $removed = array_values(array_filter($state['allocations'], static fn(array $a): bool => $a[0] === $p));
        $state['allocations'] = array_values(array_filter($state['allocations'], static fn(array $a): bool => $a[0] !== $p));
        $claimsBefore = count($state['claims']);
        $state['claims'] = array_values(array_filter($state['claims'], static fn(array $c): bool => ($c[2] ?? null) !== $p));
        $claimsRemoved = $claimsBefore - count($state['claims']);
        foreach ($removed as [, $item, $amount]) {
            if (!s02bParityAddBack($state, (string) $item, (string) $amount)) {
                $unmapped++;
                $lines[] = "DIFF (2) $name: allocation to item $item cannot be added back";
            }
        }
        $state['or_sequence_used'] = (int) ($state['or_sequence_used'] ?? 0) - 1;
        $lines[] = "ALLOWED (2) $name: taken out of the old state: payment $p, allocations " . $json($removed) . ", $claimsRemoved claim(s), 1 OR number";
    }
    foreach (['payments', 'allocations', 'billing', 'claims', 'or_sequence_used'] as $part) {
        $a = $json($state[$part] ?? null);
        $b = $json($new['state'][$part] ?? null);
        if ($a !== $b) {
            $unmapped++;
            $lines[] = "DIFF state.$part (not explained by the type-(2) postings):\n    old " . $a . "\n    new " . $b;
        }
    }
    foreach (array_diff(array_keys($old['state'] ?? []), ['payments', 'allocations', 'billing', 'claims', 'or_sequence_used']) as $part) {
        if ($json($old['state'][$part]) !== $json($new['state'][$part] ?? null)) {
            $unmapped++;
            $lines[] = "DIFF state.$part";
        }
    }

    // The race (Part 2) must be identical.
    if ($json($old['race'] ?? null) !== $json($new['race'] ?? null)) {
        $unmapped++;
        $lines[] = 'DIFF race: old ' . $json($old['race'] ?? null) . ' new ' . $json($new['race'] ?? null);
    }

    // Type (1): new selection rows; the old code stores none.
    if (($old['selections'] ?? []) !== []) {
        $unmapped++;
        $lines[] = 'DIFF selections: the old record has selection rows: ' . $json($old['selections']);
    }
    $type1 = 0;
    foreach ($new['selections'] ?? [] as $key => $selection) {
        $type1++;
        $lines[] = "ALLOWED (1) $key: new selection row " . $json($selection);
    }
    return ['unmapped' => $unmapped, 'type1' => $type1, 'type2' => $type2, 'lines' => $lines];
}

/**
 * Self-test on synthetic records (no database): proves the compare accepts exactly the explained differences.
 * @return list<array{0:bool,1:string}>
 */
function s02bStrictParityCompareSelfTest(): array
{
    $claim = static fn(string $key, string $p): array => [0 => 990811, 1 => $key, 'fingerprint_equals_c8168cb_formula' => true, 2 => $p];
    $payment = static fn(string $amount, string $or, string $change = '0.00'): array => ['student_id' => 'S1', 'billing_id' => 'B1', 'amount' => $amount,
        'change_amount' => $change, 'reference_number' => $or, 'receipt_number' => $or];
    $old = [
        'scenarios' => [
            'e1 enrollment' => ['ok' => true, 'payment' => 'P1', 'receipt' => 'OR+0', 'amount' => '1000.00', 'payment_context' => 'ENROLLMENT_PRIORITY', 'replay' => false, 'or_used' => 1],
            'r1 replay of e1' => ['ok' => true, 'payment' => 'P1', 'receipt' => 'OR+0', 'amount' => '1000.00', 'payment_context' => 'ENROLLMENT_PRIORITY', 'replay' => true, 'or_used' => 0],
            'g2 general' => ['ok' => true, 'payment' => 'P2', 'receipt' => 'OR+1', 'amount' => '50.00', 'payment_context' => 'GENERAL_PRIORITY', 'replay' => false, 'or_used' => 1],
        ],
        'state' => [
            'payments' => ['P1' => $payment('1000.00', 'OR+0'), 'P2' => $payment('50.00', 'OR+1')],
            'allocations' => [['P1', 'M', '1000.00'], ['P2', 'T', '50.00']],
            'billing' => ['B1' => ['total_amount' => '2000.00', 'remaining_balance' => '950.00', 'billing_status' => 'Partial',
                'items' => ['M' => ['1000.00', '1000.00', '0.00', 'Paid'], 'T' => ['1000.00', '50.00', '950.00', 'Partial']]]],
            'claims' => [$claim('e1', 'P1'), $claim('g2', 'P2')],
            'or_sequence_used' => 2,
        ],
        'race' => ['rounds' => 20, 'one_post_one_replay' => 20, 'bad' => 0],
        'selections' => [],
    ];
    $minimum = ['ok' => false, 'class' => 'RuntimeException', 'message' => 'Enrollment payment must be at least ₱1,000.00.', 'or_used' => 0];
    $new = $old;
    $new['scenarios'] = ['e1 enrollment' => $minimum, 'g2 general' => ['ok' => true, 'payment' => 'P1', 'receipt' => 'OR+0', 'amount' => '50.00',
        'payment_context' => 'GENERAL_PRIORITY', 'replay' => false, 'or_used' => 1]];
    $new['state'] = [
        'payments' => ['P1' => $payment('50.00', 'OR+0')],
        'allocations' => [['P1', 'T', '50.00']],
        'billing' => ['B1' => ['total_amount' => '2000.00', 'remaining_balance' => '1950.00', 'billing_status' => 'Partial',
            'items' => ['M' => ['1000.00', '0.00', '1000.00', 'Unpaid'], 'T' => ['1000.00', '50.00', '950.00', 'Partial']]]],
        'claims' => [$claim('g2', 'P1')],
        'or_sequence_used' => 1,
    ];
    $new['selections'] = ['P1' => ['CASHIER', 'ALL_OUTSTANDING', null, []]];
    // The replay of a refused scenario is a difference of its own (there is nothing to replay any more).
    $oldNoReplay = $old;
    unset($oldNoReplay['scenarios']['r1 replay of e1']);

    $results = [];
    $same = s02bStrictParityCompare($oldNoReplay, $oldNoReplay);
    $results[] = [$same['unmapped'] === 0 && $same['type2'] === [] && $same['type1'] === 0, 'S2A-2 self-test: identical records -> no difference'];
    $explained = s02bStrictParityCompare($oldNoReplay, $new);
    $results[] = [$explained['unmapped'] === 0 && $explained['type2'] === ['e1 enrollment'] && $explained['type1'] === 1,
        'S2A-2 self-test: a type-(2) scenario whose missing posting explains every state difference (renumbered labels and OR offsets) is accepted, listed by scenario id'];
    $replayLeft = s02bStrictParityCompare($old, $new);
    $results[] = [$replayLeft['unmapped'] > 0, 'S2A-2 self-test: the replay of a refused scenario is not explained -> fails'];
    $extra = $new;
    $extra['state']['payments']['P1']['change_amount'] = '0.01';
    $results[] = [s02bStrictParityCompare($oldNoReplay, $extra)['unmapped'] > 0, 'S2A-2 self-test: one leftover state difference besides the type-(2) posting -> fails (never accepted in bulk)'];
    $extraBilling = $new;
    $extraBilling['state']['billing']['B1']['items']['T'] = ['1000.00', '49.00', '951.00', 'Partial'];
    $results[] = [s02bStrictParityCompare($oldNoReplay, $extraBilling)['unmapped'] > 0, 'S2A-2 self-test: a billing difference that the missing posting does not explain -> fails'];
    $otherMessage = $new;
    $otherMessage['scenarios']['e1 enrollment']['message'] = 'Billing record not found.';
    $results[] = [s02bStrictParityCompare($oldNoReplay, $otherMessage)['unmapped'] > 0, 'S2A-2 self-test: a refusal with another message is not type (2) -> fails'];
    $oldSelections = $oldNoReplay;
    $oldSelections['selections'] = ['P1' => ['CASHIER', 'ALL_OUTSTANDING', null, []]];
    $results[] = [s02bStrictParityCompare($oldSelections, $oldNoReplay)['unmapped'] > 0, 'S2A-2 self-test: selection rows in the old record -> fails'];
    return $results;
}
