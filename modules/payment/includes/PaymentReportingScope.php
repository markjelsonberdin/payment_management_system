<?php

/**
 * Canonical predicates for official financial reporting.
 *
 * Only verified offline postings and verified live PayMongo QR Ph settlements
 * with provider intent evidence contribute to official financial reports.
 */
final class PaymentReportingScope
{
    public static function officialCondition(string $alias = ''): string
    {
        if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Invalid SQL table alias');
        }

        $prefix = $alias === '' ? '' : $alias . '.';

        return $prefix . "payment_status = 'Verified'"
            . ' AND (' . $prefix . "transaction_type <> 'Walk-in'"
            . ' OR ' . $prefix . 'verified_by IS NOT NULL)'
            . ' AND (' . $prefix . "transaction_type <> 'Payment Concern'"
            . ' OR ' . $prefix . 'verified_by IS NOT NULL)'
            . ' AND (' . $prefix . "transaction_type <> 'Online'"
            . ' OR (' . $prefix . "gateway_environment = 'live'"
            . ' AND ' . $prefix . "payment_method = 'Online'"
            . ' AND ' . $prefix . "payment_channel = 'QRPh'"
            . ' AND ' . $prefix . "payment_intent_id IS NOT NULL"
            . ' AND ' . $prefix . "payment_intent_id <> ''))";
    }
}
