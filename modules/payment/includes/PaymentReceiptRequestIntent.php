<?php
declare(strict_types=1);

final class PaymentReceiptRequestIntent
{
    /** A speculative fetch is not a user request to render a receipt copy. */
    public static function isSpeculative(array $server): bool
    {
        foreach (['HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_MOZ'] as $name) {
            $value = $server[$name] ?? null;
            if (is_string($value) && preg_match('/(?:^|[;,\s])(prefetch|prerender)(?:$|[;,\s])/i', $value) === 1) {
                return true;
            }
        }
        return false;
    }
}
