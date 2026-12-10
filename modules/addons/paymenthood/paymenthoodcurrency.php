<?php

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * How many decimals each currency has (its ISO 4217 minor unit: JPY none, USD two, KWD three), and an amount written in
 * them, as PaymentHood's merchant API v2 takes it: it refuses a value written with more decimals than its currency has,
 * "1234.00" for JPY too. The table mirrors PaymentHood's own (CurrencyMinorUnits); every currency it does not name has two.
 */
final class PaymentHoodCurrency
{
    /** ISO 4217's currencies whose minor unit is not two decimals. */
    const NON_TWO_DECIMALS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /** The decimals of a currency's ISO 4217 code, in any case ("jpy"); two for one it does not name. */
    public static function decimalsOf($currency): int
    {
        return self::NON_TWO_DECIMALS[strtoupper(trim((string) $currency))] ?? 2;
    }

    /**
     * An amount as decimal text in its currency's decimals: "1234" of JPY, "12.50" of USD, "1.500" of KWD. WHMCS's float
     * noise (1233.9999999999998) is read as the whole amount it stands for. A fraction the currency can't hold (a yen
     * fraction from tax) is written as it is, never rounded, so PaymentHood refuses it rather than charge another amount.
     */
    public static function format($amount, $currency): string
    {
        $decimals = self::decimalsOf($currency);
        $text = sprintf('%.8F', (float) (is_string($amount) ? trim($amount) : $amount));
        $point = strpos($text, '.');
        $whole = $point === false ? $text : substr($text, 0, $point);
        $fraction = $point === false ? '' : rtrim(substr($text, $point + 1), '0');
        if (strlen($fraction) > $decimals) {
            return $whole . '.' . $fraction;
        }

        return $decimals > 0 ? $whole . '.' . str_pad($fraction, $decimals, '0') : $whole;
    }
}
