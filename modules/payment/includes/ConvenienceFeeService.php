<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';

/**
 * ConvenienceFeeService
 *
 * Calculates processing fees using exact integer-centavo arithmetic (zero
 * floating-point arithmetic).
 *
 * Policies:
 * - pass_to_student: Student pays base amount + processing fee so the school receives exact base amount.
 * - absorb_by_school: Student pays exact base amount and the school absorbs the processing fee.
 */
class ConvenienceFeeService
{
    /** Rate scale factor: 100,000 allows exact integer representation of 0.03125 (3,125 / 100,000). */
    private const RATE_SCALE = 100000;

    /**
     * Exact integer PayMongo pricing rates:
     * - pct_scaled: percentage * RATE_SCALE (e.g. 1.34% -> 1340, 3.125% -> 3125)
     * - fixed_centavos: fixed fee in integer centavos (e.g. PHP 13.39 -> 1339)
     *
     * @var array<string,array{pct_scaled:int,fixed_centavos:int}>
     */
    private const RATES = [
        'qrph'  => ['pct_scaled' => 1340, 'fixed_centavos' => 0],
        'gcash' => ['pct_scaled' => 2230, 'fixed_centavos' => 0],
        'maya'  => ['pct_scaled' => 1790, 'fixed_centavos' => 0],
        'card'  => ['pct_scaled' => 3125, 'fixed_centavos' => 1339],
    ];

    /**
     * Exact centavo-safe fee calculation accepting a DECIMAL string only.
     *
     * @return array{
     *   amount_applied:string,
     *   processing_fee:string,
     *   checkout_total:string,
     *   amount_applied_centavos:int,
     *   processing_fee_centavos:int,
     *   checkout_total_centavos:int,
     *   policy:string
     * }
     */
    public function calculateFeeExact(string $amount, string $channel, string $feePolicy): array
    {
        if (!isset(self::RATES[$channel])) {
            throw new InvalidArgumentException('Invalid payment channel for fee calculation: ' . $channel);
        }

        $baseMoney = PaymentMoney::fromDecimalString($amount, PaymentMoney::maxCentavosForDecimal(10, 2));
        $baseCentavos = $baseMoney->toCentavos();
        if ($baseCentavos <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        $rate = self::RATES[$channel];
        $pctScaled = $rate['pct_scaled'];
        $fixedCentavos = $rate['fixed_centavos'];

        if ($feePolicy === 'pass_to_student') {
            // Exact half-up integer division for Gross = (Amount + Fixed) / (1 - Pct).
            $numerator = ($baseCentavos + $fixedCentavos) * self::RATE_SCALE;
            $denominator = self::RATE_SCALE - $pctScaled;
            $checkoutCentavos = self::divideHalfUp($numerator, $denominator);
            $processingFeeCentavos = $checkoutCentavos - $baseCentavos;
        } else {
            // Absorb by school: student pays exact base amount; school absorbs fee.
            $processingFeeCentavos = self::divideHalfUp($baseCentavos * $pctScaled, self::RATE_SCALE) + $fixedCentavos;
            $checkoutCentavos = $baseCentavos;
        }

        $feeMoney = PaymentMoney::fromCentavos($processingFeeCentavos);
        $checkoutMoney = PaymentMoney::fromCentavos($checkoutCentavos);

        return [
            'amount_applied' => $baseMoney->toDecimalString(),
            'processing_fee' => $feeMoney->toDecimalString(),
            'checkout_total' => $checkoutMoney->toDecimalString(),
            'amount_applied_centavos' => $baseCentavos,
            'processing_fee_centavos' => $processingFeeCentavos,
            'checkout_total_centavos' => $checkoutCentavos,
            'policy' => $feePolicy,
        ];
    }

    /**
     * Backward-compatible entry point. Prefer calculateFeeExact() with DECIMAL strings for all new callers.
     *
     * @param string|int|float $amount
     * @return array<string,mixed>
     */
    public function calculateFee(string|int|float $amount, string $channel, string $feePolicy): array
    {
        if (is_string($amount)) {
            $decimal = trim($amount);
        } elseif (is_int($amount)) {
            $decimal = $amount . '.00';
        } else {
            if (!is_finite($amount) || $amount <= 0) {
                throw new InvalidArgumentException('Amount must be greater than zero.');
            }
            $decimal = sprintf('%.2f', $amount);
        }

        return $this->calculateFeeExact($decimal, $channel, $feePolicy);
    }

    private static function divideHalfUp(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
