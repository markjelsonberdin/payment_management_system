<?php

declare(strict_types=1);

require_once __DIR__ . '/PublishedFeeScheduleReader.php';

/*
 * FS-T11: in-process implementation of PublishedFeeScheduleReader, owned by the Fee Schedule Versions module
 * of the Fee Catalogue and Policy service. Read-only. See the interface file for the contract.
 *
 * Why one SQL statement: the schedule is a version, its lines, and two scope tables. Reading them with four
 * separate queries could mix two states if an activation commits in between (for example, the old version's
 * lines with the new version's scopes) when the server runs at READ COMMITTED. One UNION ALL statement reads
 * one consistent snapshot at any isolation level, and it takes no row locks (plain SELECT only).
 */
final class FeeSchedulePublishedReader implements PublishedFeeScheduleReader
{
    /** DECIMAL(10,2) text as MariaDB returns it: digits, a point, exactly two decimals, no sign. */
    private const AMOUNT_PATTERN = '/^(0|[1-9][0-9]{0,7})\.([0-9]{2})$/';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function publishedSchedule(int $academicTermId): array
    {
        if ($academicTermId < 1) {
            throw new PublishedFeeScheduleException(PublishedFeeScheduleException::INVALID_TERM_ID, 'The term id must be a positive number.');
        }
        $term = $this->term($academicTermId);
        $rows = $this->scheduleRows($academicTermId);

        // Build groups in the order the statement returned them (version rows carry the order key).
        $groups = [];
        $groupScopes = [];
        $lineScopes = [];
        $lines = [];
        foreach ($rows as $r) {
            $vid = (int) $r['fee_group_version_id'];
            switch ($r['row_kind']) {
                case 'V':
                    $groups[$vid] = $this->versionRow($r);
                    break;
                case 'L':
                    $lines[$vid][] = $r;
                    break;
                case 'GS':
                    $groupScopes[$vid][$r['dimension']][] = (string) $r['scope_value'];
                    break;
                case 'LS':
                    $lineScopes[(int) $r['fee_breakdown_line_id']][$r['dimension']][] = (string) $r['scope_value'];
                    break;
            }
        }

        $out = [];
        $grandTotal = 0;
        foreach ($groups as $vid => $g) {
            // Group applicability: a narrowed dimension must name at least one value (FS-07 activation rule).
            $g['programs'] = $groupScopes[$vid]['PROGRAM'] ?? [];
            $g['year_levels'] = $groupScopes[$vid]['YEAR_LEVEL'] ?? [];
            if ((!$g['applies_to_all_programs'] && $g['programs'] === []) || (!$g['applies_to_all_year_levels'] && $g['year_levels'] === [])) {
                $this->invalid('A narrowed group version has no scope values.', ['fee_group_version_id' => $vid]);
            }
            if ($g['applies_to_all_programs'] && $g['programs'] !== [] || $g['applies_to_all_year_levels'] && $g['year_levels'] !== []) {
                $this->invalid('A group version applies to all but also lists scope values.', ['fee_group_version_id' => $vid]);
            }

            // Lines: an Active version always has at least one line (activation check HAS_LINES).
            $versionLines = $lines[$vid] ?? [];
            if ($versionLines === []) {
                $this->invalid('An Active group version has no lines.', ['fee_group_version_id' => $vid]);
            }
            $total = 0;
            $g['lines'] = [];
            foreach ($versionLines as $l) {
                $line = $this->lineRow($l, $vid, $lineScopes);
                $total += $line['amount_centavos'];
                $g['lines'][] = $line;
            }
            $g['total_centavos'] = $total;
            $g['total_amount'] = self::centavosToText($total);
            $grandTotal += $total;
            $out[] = $g;
        }

        return [
            'contract' => self::CONTRACT_VERSION,
            'term' => $term,
            'groups' => $out,
            'total_amount' => self::centavosToText($grandTotal),
            'total_centavos' => $grandTotal,
        ];
    }

    /** Exact DECIMAL text to integer centavos, by string handling only (never a float). */
    public static function textToCentavos(string $amount): int
    {
        if (!preg_match(self::AMOUNT_PATTERN, $amount, $m)) {
            throw new PublishedFeeScheduleException(PublishedFeeScheduleException::PUBLISHED_SCHEDULE_INVALID,
                'A stored amount is not an exact two-decimal value.', ['amount' => $amount]);
        }
        return (int) $m[1] * 100 + (int) $m[2];
    }

    /** Integer centavos to exact two-decimal text (never a float). */
    public static function centavosToText(int $centavos): string
    {
        if ($centavos < 0) {
            throw new PublishedFeeScheduleException(PublishedFeeScheduleException::PUBLISHED_SCHEDULE_INVALID, 'A total is negative.');
        }
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return array<string,mixed> */
    private function term(int $termId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.academic_term_id, y.ay_code, t.semester_type, t.term_name, t.status, t.start_date, t.end_date
             FROM academic_terms t JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE t.academic_term_id = ?'
        );
        $stmt->execute([$termId]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            throw new PublishedFeeScheduleException(PublishedFeeScheduleException::TERM_NOT_FOUND, 'The academic term does not exist.',
                ['academic_term_id' => $termId]);
        }
        return [
            'academic_term_id' => (int) $t['academic_term_id'], 'ay_code' => (string) $t['ay_code'],
            'semester_type' => (string) $t['semester_type'], 'term_name' => (string) $t['term_name'],
            'status' => (string) $t['status'], 'start_date' => (string) $t['start_date'], 'end_date' => (string) $t['end_date'],
        ];
    }

    /**
     * One statement, four row kinds: V = Active version (+ its catalogue group), L = line, GS = group scope,
     * LS = line scope. Every part is limited to Active versions of the term. Columns not used by a kind are NULL.
     * @return list<array<string,mixed>>
     */
    private function scheduleRows(int $termId): array
    {
        $active = "v.academic_term_id = ? AND v.status = 'Active'";
        $sql = "
            SELECT 'V' AS row_kind, 1 AS kind_order, v.fee_group_version_id, v.version_no, v.activated_at,
                   v.fee_catalog_group_id, g.group_code, v.category_code_snapshot, v.group_name_snapshot,
                   g.allocation_priority, g.excluded_from_enrollment_priority, g.billing_basis,
                   v.applies_to_all_programs, v.applies_to_all_year_levels,
                   NULL AS fee_breakdown_line_id, NULL AS fee_id, NULL AS fee_code, NULL AS breakdown_name_snapshot,
                   NULL AS amount, NULL AS behavior, NULL AS sort_order, NULL AS inherits_programs, NULL AS inherits_year_levels,
                   NULL AS dimension, NULL AS scope_value
            FROM fee_group_versions v JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
            WHERE $active
            UNION ALL
            SELECT 'L', 2, v.fee_group_version_id, NULL, NULL, v.fee_catalog_group_id, NULL, NULL, NULL,
                   g.allocation_priority, NULL, NULL, NULL, NULL,
                   l.fee_breakdown_line_id, l.fee_id, f.fee_code, l.breakdown_name_snapshot,
                   CAST(l.amount AS CHAR), l.behavior, l.sort_order, l.inherits_programs, l.inherits_year_levels,
                   NULL, NULL
            FROM fee_group_versions v JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
            JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id
            LEFT JOIN fees f ON f.fee_id = l.fee_id
            WHERE $active
            UNION ALL
            SELECT 'GS', 3, v.fee_group_version_id, NULL, NULL, v.fee_catalog_group_id, NULL, NULL, NULL,
                   g.allocation_priority, NULL, NULL, NULL, NULL,
                   NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
                   s.dimension, s.scope_value
            FROM fee_group_versions v JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
            JOIN fee_group_version_scopes s ON s.fee_group_version_id = v.fee_group_version_id
            WHERE $active
            UNION ALL
            SELECT 'LS', 4, v.fee_group_version_id, NULL, NULL, v.fee_catalog_group_id, NULL, NULL, NULL,
                   g.allocation_priority, NULL, NULL, NULL, NULL,
                   l.fee_breakdown_line_id, NULL, NULL, NULL, NULL, NULL, l.sort_order, NULL, NULL,
                   ls.dimension, ls.scope_value
            FROM fee_group_versions v JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
            JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id
            JOIN fee_breakdown_line_scopes ls ON ls.fee_breakdown_line_id = l.fee_breakdown_line_id
            WHERE $active
            ORDER BY allocation_priority IS NULL, allocation_priority, fee_catalog_group_id, kind_order, sort_order, dimension, scope_value";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$termId, $termId, $termId, $termId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    private function versionRow(array $r): array
    {
        $vid = (int) $r['fee_group_version_id'];
        // The database CHECK chk_fgv_state already requires these for Active rows; the reader checks again (fail closed).
        foreach (['group_name_snapshot', 'category_code_snapshot', 'applies_to_all_programs', 'applies_to_all_year_levels', 'activated_at'] as $col) {
            if ($r[$col] === null || $r[$col] === '') {
                $this->invalid("An Active group version is missing $col.", ['fee_group_version_id' => $vid]);
            }
        }
        return [
            'fee_group_version_id' => $vid, 'version_no' => (int) $r['version_no'], 'activated_at' => (string) $r['activated_at'],
            'fee_catalog_group_id' => (int) $r['fee_catalog_group_id'], 'group_code' => (string) $r['group_code'],
            'category_code' => (string) $r['category_code_snapshot'], 'group_name' => (string) $r['group_name_snapshot'],
            'allocation_priority' => $r['allocation_priority'] === null ? null : (int) $r['allocation_priority'],
            'excluded_from_enrollment_priority' => (int) $r['excluded_from_enrollment_priority'] === 1,
            'billing_basis' => in_array((string) ($r['billing_basis'] ?? 'FIXED'), ['FIXED', 'PER_UNIT'], true) ? (string) $r['billing_basis'] : 'FIXED',
            'applies_to_all_programs' => (int) $r['applies_to_all_programs'] === 1,
            'programs' => [],
            'applies_to_all_year_levels' => (int) $r['applies_to_all_year_levels'] === 1,
            'year_levels' => [],
        ];
    }

    /**
     * @param array<int,array<string,list<string>>> $lineScopes
     * @return array<string,mixed>
     */
    private function lineRow(array $l, int $vid, array $lineScopes): array
    {
        $lid = (int) $l['fee_breakdown_line_id'];
        if ($l['breakdown_name_snapshot'] === null || $l['breakdown_name_snapshot'] === '') {
            $this->invalid('An Active line is missing its breakdown name snapshot.', ['fee_breakdown_line_id' => $lid]);
        }
        if (!in_array($l['behavior'], ['Standard', 'One-Time'], true)) {
            $this->invalid('An Active line has an unknown behavior.', ['fee_breakdown_line_id' => $lid]);
        }
        $centavos = self::textToCentavos((string) $l['amount']);
        if ($centavos <= 0) {
            $this->invalid('An Active line amount is not more than zero.', ['fee_breakdown_line_id' => $lid]);
        }
        // Narrowing (J2): inherits = 1 means "same as the group" (NULL); 0 means a non-empty list of its own.
        $programs = (int) $l['inherits_programs'] === 1 ? null : ($lineScopes[$lid]['PROGRAM'] ?? []);
        $years = (int) $l['inherits_year_levels'] === 1 ? null : ($lineScopes[$lid]['YEAR_LEVEL'] ?? []);
        if ($programs === [] || $years === []) {
            $this->invalid('A narrowed line has no scope values.', ['fee_breakdown_line_id' => $lid]);
        }
        return [
            'fee_breakdown_line_id' => $lid, 'fee_id' => (int) $l['fee_id'], 'fee_code' => $l['fee_code'] === null ? null : (string) $l['fee_code'],
            'breakdown_name' => (string) $l['breakdown_name_snapshot'],
            // The amount text exactly as stored in DECIMAL(10,2); CAST(... AS CHAR) keeps it text on every driver.
            'amount' => (string) $l['amount'], 'amount_centavos' => $centavos,
            'behavior' => (string) $l['behavior'], 'line_order' => (int) $l['sort_order'],
            'programs' => $programs, 'year_levels' => $years,
        ];
    }

    private function invalid(string $message, array $details): never
    {
        throw new PublishedFeeScheduleException(PublishedFeeScheduleException::PUBLISHED_SCHEDULE_INVALID, $message, $details);
    }
}
