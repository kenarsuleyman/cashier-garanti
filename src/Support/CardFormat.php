<?php

namespace CashierGaranti\Support;

use CashierCore\Exceptions\InvalidGatewayRequest;

/**
 * Garanti's formats for expiry dates, currencies and card brands.
 */
final class CardFormat
{
    /** ISO alpha => ISO numeric, as Switch expects them. */
    public const CURRENCIES = ['TRY' => '949', 'USD' => '840', 'EUR' => '978', 'GBP' => '826'];

    /** "5" or "05" => "05". */
    public static function month(string|int $month): string
    {
        return str_pad(ltrim((string) $month, '0') ?: '0', 2, '0', STR_PAD_LEFT);
    }

    /** "2030" or "30" => "30". */
    public static function year(string|int $year): string
    {
        return substr((string) $year, -2);
    }

    /** "30" => 2030. */
    public static function fullYear(string|int $year): int
    {
        $year = (string) $year;

        return (int) (strlen($year) === 2 ? '20'.$year : $year);
    }

    public static function currencyNumber(string $currency): string
    {
        return self::CURRENCIES[$currency] ?? throw new InvalidGatewayRequest("Garanti does not support {$currency}.");
    }

    public static function currencyCode(string|int|null $number, string $default = 'TRY'): string
    {
        return array_search((string) $number, self::CURRENCIES, true) ?: $default;
    }

    public static function brand(?string $bin): ?string
    {
        return match (true) {
            $bin === null || $bin === '' => null,
            str_starts_with($bin, '4') => 'VISA',
            preg_match('/^(5[1-5]|2[2-7])/', $bin) === 1 => 'MASTER_CARD',
            preg_match('/^(9792|65)/', $bin) === 1 => 'TROY',
            preg_match('/^3[47]/', $bin) === 1 => 'AMERICAN_EXPRESS',
            default => null,
        };
    }
}
