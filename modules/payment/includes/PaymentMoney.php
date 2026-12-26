<?php
declare(strict_types=1);

/**
 * Immutable non-negative money value for SMS2 Payment calculations.
 *
 * Values are stored as integer centavos. Database DECIMAL values must enter
 * through fromDecimalString(); floats are deliberately rejected.
 */
final class PaymentMoney
{
    private function __construct(private readonly int $centavos)
    {
        self::require64BitRuntime();

        if ($centavos < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * Parse a decimal value without passing through binary floating point.
     *
     * @param mixed $value Must be a string such as "1250", "1250.5", or "1250.50".
     * @param mixed $maxCentavos Optional verified storage ceiling in centavos.
     */
    public static function fromDecimalString(mixed $value, mixed $maxCentavos = null): self
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Money must be supplied as a decimal string.');
        }

        $normalized = trim($value);
        if (!preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $normalized, $matches)) {
            throw new InvalidArgumentException(
                'Money must be a non-negative decimal string with at most two fractional digits.'
            );
        }

        $limit = self::normalizeLimit($maxCentavos);
        $wholeDigits = ltrim($matches[1], '0');
        if ($wholeDigits === '') {
            $wholeDigits = '0';
        }

        $maximumWhole = (string) intdiv($limit, 100);
        if (strlen($wholeDigits) > strlen($maximumWhole)
            || (strlen($wholeDigits) === strlen($maximumWhole)
                && strcmp($wholeDigits, $maximumWhole) > 0)) {
            throw new OverflowException('Money exceeds the configured centavo limit.');
        }

        $wholeCentavos = ((int) $wholeDigits) * 100;
        $fractionDigits = str_pad($matches[2] ?? '', 2, '0', STR_PAD_RIGHT);
        $fractionCentavos = (int) $fractionDigits;

        if ($fractionCentavos > $limit - $wholeCentavos) {
            throw new OverflowException('Money exceeds the configured centavo limit.');
        }

        return new self($wholeCentavos + $fractionCentavos);
    }

    /**
     * Create a value from integer centavos.
     *
     * @param mixed $centavos Must be an integer; floats are rejected.
     * @param mixed $maxCentavos Optional verified storage ceiling in centavos.
     */
    public static function fromCentavos(mixed $centavos, mixed $maxCentavos = null): self
    {
        if (!is_int($centavos)) {
            throw new InvalidArgumentException('Centavos must be supplied as an integer.');
        }
        if ($centavos < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }
        if ($centavos > self::normalizeLimit($maxCentavos)) {
            throw new OverflowException('Money exceeds the configured centavo limit.');
        }

        return new self($centavos);
    }

    /**
     * Return the largest centavo value representable by DECIMAL(p, 2).
     *
     * The precision must be verified from the target schema. Values that exceed
     * the current PHP integer width are rejected instead of truncated.
     */
    public static function maxCentavosForDecimal(mixed $precision, mixed $scale = 2): int
    {
        self::require64BitRuntime();

        if (!is_int($precision) || !is_int($scale) || $scale !== 2 || $precision < $scale) {
            throw new InvalidArgumentException('Money columns must use a verified DECIMAL(p, 2) precision.');
        }

        $runtimeMaximum = (string) PHP_INT_MAX;
        if ($precision > strlen($runtimeMaximum)) {
            throw new OverflowException('DECIMAL precision exceeds the PHP integer-centavo range.');
        }

        $maximumDigits = str_repeat('9', $precision);
        if (strlen($maximumDigits) > strlen($runtimeMaximum)
            || (strlen($maximumDigits) === strlen($runtimeMaximum)
                && strcmp($maximumDigits, $runtimeMaximum) > 0)) {
            throw new OverflowException('DECIMAL precision exceeds the PHP integer-centavo range.');
        }

        return (int) $maximumDigits;
    }

    /** Add two values, enforcing PHP and optional database storage limits. */
    public function add(self $other, mixed $maxCentavos = null): self
    {
        $limit = self::normalizeLimit($maxCentavos);
        if ($other->centavos > PHP_INT_MAX - $this->centavos) {
            throw new OverflowException('Money addition exceeds the PHP integer-centavo range.');
        }

        $sum = $this->centavos + $other->centavos;
        if ($sum > $limit) {
            throw new OverflowException('Money addition exceeds the configured centavo limit.');
        }

        return new self($sum);
    }

    /** Subtract without allowing an implicit negative billing/credit amount. */
    public function subtract(self $other): self
    {
        if ($other->centavos > $this->centavos) {
            throw new UnderflowException('Money subtraction would produce a negative value.');
        }

        return new self($this->centavos - $other->centavos);
    }

    public function compareTo(self $other): int
    {
        return $this->centavos <=> $other->centavos;
    }

    public function equals(self $other): bool
    {
        return $this->centavos === $other->centavos;
    }

    public function isZero(): bool
    {
        return $this->centavos === 0;
    }

    public function toCentavos(): int
    {
        return $this->centavos;
    }

    /** Format exactly two decimal places without using float formatting. */
    public function toDecimalString(): string
    {
        $whole = intdiv($this->centavos, 100);
        $fraction = $this->centavos % 100;

        return $whole . '.' . str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Parse a signed decimal string, integer, or PaymentMoney into exact integer centavos.
     * Binary floats are deliberately rejected to prevent IEEE-754 rounding drift.
     */
    public static function signedCentavosFromDecimal(mixed $value): int
    {
        self::require64BitRuntime();

        if ($value instanceof self) {
            return $value->centavos;
        }
        if (is_int($value)) {
            $maxWhole = intdiv(PHP_INT_MAX, 100);
            if ($value > $maxWhole || $value < -$maxWhole) {
                throw new OverflowException('Money exceeds the PHP integer-centavo range.');
            }
            return $value * 100;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Money must be supplied as a decimal string or integer.');
        }

        $normalized = trim($value);
        if ($normalized === '') {
            throw new InvalidArgumentException('Money decimal string cannot be empty.');
        }

        $negative = false;
        if ($normalized[0] === '-' || $normalized[0] === '+') {
            $negative = ($normalized[0] === '-');
            $normalized = substr($normalized, 1);
        }

        if (!preg_match('/\A([0-9]+)(?:\.([0-9]{1,2})0*)?\z/', $normalized, $matches)) {
            throw new InvalidArgumentException(
                'Money must be a decimal string with at most two significant fractional digits.'
            );
        }

        $canonical = $matches[1] . (isset($matches[2]) ? '.' . $matches[2] : '');
        $centavos = self::fromDecimalString($canonical)->toCentavos();

        return $negative ? -$centavos : $centavos;
    }

    /** Format integer centavos (including negative values) as an exact DECIMAL(p, 2) string. */
    public static function signedCentavosToDecimalString(int $centavos): string
    {
        self::require64BitRuntime();

        $negative = $centavos < 0;
        $abs = $negative ? -$centavos : $centavos;
        $whole = intdiv($abs, 100);
        $fraction = $abs % 100;

        return ($negative ? '-' : '') . $whole . '.' . str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }

    /** Format an exact decimal string, integer, or PaymentMoney as Philippine Peso text without floats. */
    public static function formatPeso(mixed $value, bool $spaceAfterSymbol = false): string
    {
        $centavos = self::signedCentavosFromDecimal($value);
        $negative = $centavos < 0;
        $abs = $negative ? -$centavos : $centavos;
        $wholeStr = (string) intdiv($abs, 100);
        $fractionStr = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $wholeStr) ?? $wholeStr;
        $prefix = $spaceAfterSymbol ? '₱ ' : '₱';

        return ($negative ? '-' : '') . $prefix . $grouped . '.' . $fractionStr;
    }

    private static function normalizeLimit(mixed $maxCentavos): int
    {
        self::require64BitRuntime();

        if ($maxCentavos === null) {
            return PHP_INT_MAX;
        }
        if (!is_int($maxCentavos) || $maxCentavos < 0) {
            throw new InvalidArgumentException('The centavo limit must be a non-negative integer.');
        }

        return $maxCentavos;
    }

    private static function require64BitRuntime(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new LogicException('PaymentMoney requires a 64-bit PHP integer runtime.');
        }
    }
}

