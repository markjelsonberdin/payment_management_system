<?php

declare(strict_types=1);

/*
 * S0-2c strict parity compare for tests/payment-concern-verify-ledger-mariadb-regression.php --compare.
 *
 * Every scenario runs on its own fixture student, billing and concern, so all rows a scenario can change form one group:
 * the concern row(s), the student's payments, their allocations, the billing and item balances and the notifications.
 * The selection and key rows are kept apart. The initial group (taken right after the fixtures were created) must be
 * identical in both runs. Only these differences are allowed, each one listed by scenario id; anything else fails:
 *   (1) new selection and key rows (the 3b3e3ff code writes none);
 *   (2) allocation by ALL_OUTSTANDING instead of ENROLLMENT_PRIORITY: both runs posted the same payment and only the
 *       allocations and balances differ;
 *   (3) a refusal the new code adds: the new run refuses with the channel message (AC-41.26), the path (A) message (C-4)
 *       or the amount message (more than two decimals, an exponent, a sign, a leading zero), and writes nothing;
 *   (4) the payment_channel = 'Bank' fix (C-7): the old run fails at its INSERT because the schema's ENUM has no
 *       'Bank Transfer' (or no such payment_method), writing nothing; the new run posts, or refuses and writes nothing.
 * A scenario whose old run wrote something and whose new run wrote something else, outside (2), is unmapped.
 */

const S02C_TYPE3_MESSAGES = [
    'Not a supported channel. Please pay online by QR Ph.',
    'This concern is linked to an unposted payment. Hold it and contact MIS.',
    'Verified amount, reference, and transaction date are required.',
];
const S02C_ENUM_TRUNCATION = "/1265 Data truncated for column '(payment_channel|payment_method)'/";

/** @return array{unmapped:int,type1:int,type2:list<string>,type3:list<string>,type4:list<string>,lines:list<string>} */
function s02cConcernParityCompare(array $old, array $new): array
{
    $json = static fn(mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE);
    $core = static function (?array $group): ?array {
        if ($group === null) return null;
        unset($group['selections'], $group['keys']);
        return $group;
    };
    $r = ['unmapped' => 0, 'type1' => 0, 'type2' => [], 'type3' => [], 'type4' => [], 'lines' => []];
    $names = array_unique(array_merge(array_keys($old['scenarios'] ?? []), array_keys($new['scenarios'] ?? [])));
    foreach ($names as $name) {
        $o = $old['scenarios'][$name] ?? null;
        $n = $new['scenarios'][$name] ?? null;
        $og = $core($old['groups'][$name] ?? null);
        $ng = $core($new['groups'][$name] ?? null);
        $oi = $core($old['initial'][$name] ?? null);
        $ni = $core($new['initial'][$name] ?? null);
        if ($o === null || $n === null || $json($oi) !== $json($ni)) {
            $r['unmapped']++;
            $r['lines'][] = "DIFF $name: the scenario or its initial fixture state is not the same in both runs";
            continue;
        }
        if ($json($o) === $json($n) && $json($og) === $json($ng)) continue;
        $newRefused = ($n['ok'] ?? true) === false;
        $oldRefused = ($o['ok'] ?? true) === false;
        if ($newRefused && in_array($n['message'] ?? '', S02C_TYPE3_MESSAGES, true) && $json($ng) === $json($ni)) {
            $r['type3'][] = (string) $name;
            $r['lines'][] = "ALLOWED (3) $name: refused now with " . $json($n['message']) . ', nothing written; old: '
                . ($oldRefused ? 'refused with ' . $json($o['message'] ?? '') : 'posted');
            continue;
        }
        if ($oldRefused && preg_match(S02C_ENUM_TRUNCATION, (string) ($o['message'] ?? '')) && $json($og) === $json($oi)
            && (!$newRefused || $json($ng) === $json($ni))) {
            $r['type4'][] = (string) $name;
            $r['lines'][] = "ALLOWED (4) $name: the old INSERT fails on the payments ENUM (nothing written); now "
                . ($newRefused ? 'refused with ' . $json($n['message'] ?? '') . ', nothing written' : 'posted');
            continue;
        }
        if (!$oldRefused && !$newRefused) {
            $oc = $og;
            $nc = $ng;
            unset($oc['allocations'], $oc['billing'], $nc['allocations'], $nc['billing']);
            if ($json($oc) === $json($nc)) {
                $r['type2'][] = (string) $name;
                $r['lines'][] = "ALLOWED (2) $name: same payment, allocations by ALL_OUTSTANDING: old " . $json($og['allocations'] ?? []) . ' new ' . $json($ng['allocations'] ?? []);
                continue;
            }
        }
        $r['unmapped']++;
        $r['lines'][] = "DIFF $name:\n    old " . $json($o) . ' ' . $json($og) . "\n    new " . $json($n) . ' ' . $json($ng);
    }
    // Fixture students that belong to no scenario must be identical.
    foreach (array_unique(array_merge(array_keys($old['extra'] ?? []), array_keys($new['extra'] ?? []))) as $label) {
        if ($json($old['extra'][$label] ?? null) !== $json($new['extra'][$label] ?? null)) {
            $r['unmapped']++;
            $r['lines'][] = "DIFF extra fixture $label: old " . $json($old['extra'][$label] ?? null) . ' new ' . $json($new['extra'][$label] ?? null);
        }
    }
    // Type (1): the old code writes no selection or key row.
    foreach ($old['groups'] ?? [] as $name => $group) {
        if (($group['selections'] ?? []) !== [] || ($group['keys'] ?? []) !== []) {
            $r['unmapped']++;
            $r['lines'][] = "DIFF $name: the old run has selection or key rows";
        }
    }
    foreach ($new['groups'] ?? [] as $name => $group) {
        foreach (['selections', 'keys'] as $part) {
            foreach ($group[$part] ?? [] as $label => $value) {
                $r['type1']++;
                $r['lines'][] = "ALLOWED (1) $name: new " . rtrim($part, 's') . " row $label " . $json($value);
            }
        }
    }
    return $r;
}

/** @return list<array{0:bool,1:string}> */
function s02cConcernParityCompareSelfTest(): array
{
    $initial = ['concerns' => [['Pending', null]], 'payments' => [], 'allocations' => [], 'billing' => ['B' => '100.00'], 'notifications' => [], 'selections' => [], 'keys' => []];
    $posted = ['concerns' => [['Verified', '@s']], 'payments' => ['@s' => ['Bank']], 'allocations' => [['@s', 'A', '10.00']], 'billing' => ['B' => '90.00'], 'notifications' => [],
        'selections' => ['@s' => ['CONCERN', 'ALL_OUTSTANDING']], 'keys' => ['@s' => 'concern:1']];
    $truncated = ['ok' => false, 'class' => 'PDOException', 'message' => "SQLSTATE[01000]: Warning: 1265 Data truncated for column 'payment_channel' at row 1"];
    $record = static fn(array $scenario, array $group, array $extra = []): array => ['scenarios' => ['s' => $scenario], 'groups' => ['s' => $group], 'initial' => ['s' => $initial], 'extra' => $extra];
    $plainGroup = $initial;
    $results = [];
    $same = s02cConcernParityCompare($record(['ok' => false, 'message' => 'x'], $plainGroup), $record(['ok' => false, 'message' => 'x'], $plainGroup));
    $results[] = [$same['unmapped'] === 0 && $same['type1'] === 0, 'S0-2c compare self-test: identical records -> no difference'];
    $four = s02cConcernParityCompare($record($truncated, $plainGroup), $record(['ok' => true], $posted));
    $results[] = [$four['unmapped'] === 0 && $four['type4'] === ['s'] && $four['type1'] === 2, 'S0-2c compare self-test: old ENUM failure, new posting -> (4) and (1), listed by scenario id'];
    $three = s02cConcernParityCompare($record(['ok' => true], array_replace($posted, ['selections' => [], 'keys' => []])),
        $record(['ok' => false, 'message' => 'This concern is linked to an unposted payment. Hold it and contact MIS.'], $plainGroup));
    $results[] = [$three['unmapped'] === 0 && $three['type3'] === ['s'], 'S0-2c compare self-test: old posted, new refuses with the C-4 message and writes nothing -> (3)'];
    $wrote = s02cConcernParityCompare($record(['ok' => true], array_replace($posted, ['selections' => [], 'keys' => []])),
        $record(['ok' => false, 'message' => 'Not a supported channel. Please pay online by QR Ph.'], array_replace($plainGroup, ['billing' => ['B' => '95.00']])));
    $results[] = [$wrote['unmapped'] > 0, 'S0-2c compare self-test: a type-(3) refusal that still changed a balance -> fails'];
    $oldWrote = s02cConcernParityCompare($record($truncated, array_replace($plainGroup, ['billing' => ['B' => '90.00']])), $record(['ok' => true], $posted));
    $results[] = [$oldWrote['unmapped'] > 0, 'S0-2c compare self-test: an old ENUM failure that still wrote something -> fails'];
    $otherMessage = s02cConcernParityCompare($record(['ok' => false, 'message' => 'a'], $plainGroup), $record(['ok' => false, 'message' => 'b'], $plainGroup));
    $results[] = [$otherMessage['unmapped'] > 0, 'S0-2c compare self-test: a changed refusal message outside (3) and (4) -> fails'];
    $extra = s02cConcernParityCompare($record($truncated, $plainGroup, ['X' => ['B' => '1.00']]), $record(['ok' => true], $posted, ['X' => ['B' => '2.00']]));
    $results[] = [$extra['unmapped'] > 0, 'S0-2c compare self-test: a change on a fixture outside every scenario -> fails'];
    $oldKeys = s02cConcernParityCompare($record(['ok' => true], $posted), $record(['ok' => true], $posted));
    $results[] = [$oldKeys['unmapped'] > 0, 'S0-2c compare self-test: selection or key rows in the old record -> fails'];
    return $results;
}
