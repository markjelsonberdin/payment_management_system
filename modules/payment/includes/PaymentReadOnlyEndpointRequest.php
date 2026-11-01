<?php
declare(strict_types=1);

/** Request parsing shared by existing GET-only receipt and export routes. */
final class PaymentReadOnlyEndpointRequest
{
    public static function isGet(string $method): bool
    {
        return $method === 'GET';
    }

    /** Missing ID is null; malformed or non-positive ID is rejected. */
    public static function optionalPositiveId(mixed $value): ?int
    {
        if ($value === null) return null;
        if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException('Invalid record ID');
        $text = (string) $value;
        if (!preg_match('/^[1-9][0-9]*$/D', $text)) throw new InvalidArgumentException('Invalid record ID');
        $id = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new InvalidArgumentException('Invalid record ID');
        return $id;
    }
}
