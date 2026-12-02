<?php

namespace Tests\Unit;

use App\Modules\Sales\ThaiBahtText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ThaiBahtTextTest extends TestCase
{
    /**
     * @return array<string, array{float, string}>
     */
    public static function amounts(): array
    {
        return [
            'zero' => [0, 'ศูนย์บาทถ้วน'],
            'one' => [1, 'หนึ่งบาทถ้วน'],
            'eleven uses เอ็ด' => [11, 'สิบเอ็ดบาทถ้วน'],
            'twenty-one uses ยี่สิบเอ็ด' => [21, 'ยี่สิบเอ็ดบาทถ้วน'],
            'hundred and one' => [101, 'หนึ่งร้อยเอ็ดบาทถ้วน'],
            'quotation total' => [360, 'สามร้อยหกสิบบาทถ้วน'],
            'with satang' => [1250.5, 'หนึ่งพันสองร้อยห้าสิบบาทห้าสิบสตางค์'],
            'satang only' => [0.25, 'ยี่สิบห้าสตางค์'],
            'one million' => [1_000_000, 'หนึ่งล้านบาทถ้วน'],
            'million and one' => [1_000_001, 'หนึ่งล้านเอ็ดบาทถ้วน'],
            'twenty-one million' => [21_000_000, 'ยี่สิบเอ็ดล้านบาทถ้วน'],
            'large mixed' => [1_234_567.89, 'หนึ่งล้านสองแสนสามหมื่นสี่พันห้าร้อยหกสิบเจ็ดบาทแปดสิบเก้าสตางค์'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_amount_is_spelled_in_thai(float $amount, string $expected): void
    {
        $this->assertSame($expected, ThaiBahtText::convert($amount));
    }
}
