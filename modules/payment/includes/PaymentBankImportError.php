<?php
declare(strict_types=1);
require_once __DIR__ . '/bank_recon/BankStatementValidationException.php';

final class PaymentBankImportError
{
    public static function response(Throwable $error): array
    {
        if ($error instanceof BankStatementValidationException) {
            return [400, $error->getMessage()];
        }

        return [503, 'Bank statement import is temporarily unavailable.'];
    }
}
