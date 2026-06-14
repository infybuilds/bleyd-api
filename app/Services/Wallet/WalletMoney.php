<?php

namespace App\Services\Wallet;

class WalletMoney
{
    public static function decimalToMinor(string|int|float $value): int
    {
        $normalized = trim((string) $value);

        if ($normalized === '') {
            return 0;
        }

        return (int) round(((float) $normalized) * 100);
    }

    public static function minorToDecimal(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }
}
