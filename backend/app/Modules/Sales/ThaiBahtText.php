<?php

namespace App\Modules\Sales;

/**
 * Spells an amount in Thai the way it is written on invoices and quotations, e.g. 1250.50 → "หนึ่งพันสองร้อยห้าสิบบาทห้าสิบสตางค์".
 */
final class ThaiBahtText
{
    private const DIGITS = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'];

    private const PLACES = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];

    public static function convert(float $amount): string
    {
        $satangTotal = (int) round(abs($amount) * 100);
        $baht = intdiv($satangTotal, 100);
        $satang = $satangTotal % 100;

        if ($baht === 0 && $satang === 0) {
            return 'ศูนย์บาทถ้วน';
        }

        $text = $baht > 0 ? self::number($baht).'บาท' : '';

        return $text.($satang === 0 ? 'ถ้วน' : self::number($satang).'สตางค์');
    }

    private static function number(int $n, bool $hasHigher = false): string
    {
        if ($n >= 1_000_000) {
            return self::number(intdiv($n, 1_000_000), $hasHigher).'ล้าน'.self::number($n % 1_000_000, true);
        }

        $text = '';
        $digits = str_split(strrev((string) $n));
        foreach (array_reverse($digits, true) as $place => $digit) {
            $d = (int) $digit;
            if ($d === 0) {
                continue;
            }
            $text .= match (true) {
                $place === 1 && $d === 1 => 'สิบ',
                $place === 1 && $d === 2 => 'ยี่สิบ',
                $place === 0 && $d === 1 && ($n > 1 || $hasHigher) => 'เอ็ด',
                default => self::DIGITS[$d].self::PLACES[$place],
            };
        }

        return $text;
    }
}
