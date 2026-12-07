<?php

namespace Tests\Feature;

use App\Console\Commands\ImportBarcodeProductImages;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportBarcodeProductImagesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_barcode_normalizer_filters_internal_bplus_codes_and_unwraps_gtin14(): void
    {
        $this->assertSame('8850206011025', ImportBarcodeProductImages::normalizeRetailBarcode('8850206011025', '206001'));
        $this->assertSame('8850206011025', ImportBarcodeProductImages::normalizeRetailBarcode('08850206011025', '206001'));
        $this->assertNull(ImportBarcodeProductImages::normalizeRetailBarcode('0000002060011', '206001'));
        $this->assertNull(ImportBarcodeProductImages::normalizeRetailBarcode('2123456789012', '206001'));
        $this->assertNull(ImportBarcodeProductImages::normalizeRetailBarcode('2060010000004', '206001'));
        $this->assertNull(ImportBarcodeProductImages::normalizeRetailBarcode('123456', '206001'));
    }

    public function test_command_imports_valid_retail_images_skips_junk_and_preserves_hero_skus(): void
    {
        Storage::fake('public');

        $validJpg = $this->makeValidTestJpeg(320, 420);
        $this->assertGreaterThanOrEqual(2500, strlen($validJpg));

        $this->seedProduct('208226', 'Packing/บรรจุภัณฑ์', '#SB ชามใส PP-45', '/storage/products/hero/existing.webp');
        $this->seedPrice('208226', '8850000000001', 1);

        $this->seedProduct('206001', 'เครื่องปรุงรส', 'ซีอิ๊วขาวเด็กสมบูรณ์', null);
        $this->seedPrice('206001', '08850206011025', 1);
        $this->seedPrice('206001', '8850206011099', 12);

        $this->seedProduct('206002', 'เครื่องปรุงรส', 'ซอสตัวอย่างรูปเล็ก', null);
        $this->seedPrice('206002', '8850206011032', 1);

        $this->seedProduct('206003', 'เครื่องปรุงรส', 'ซอสตัวอย่างไอคอน', null);
        $this->seedPrice('206003', '8850206011049', 1);

        $this->seedProduct('104001', 'ไก่สด', 'สินค้าชั่งน้ำหนัก', null);
        $this->seedPrice('104001', '2000001040015', 1);

        Http::fake([
            'https://world.openfoodfacts.org/api/v2/search*' => Http::response([
                'products' => [
                    [
                        'code' => '8850206011025',
                        'product_name' => 'Healthy Boy Soy Sauce',
                        'image_front_url' => 'https://images.openfoodfacts.org/images/products/885/020/601/1025/front_en.1.400.jpg',
                    ],
                    [
                        'code' => '8850206011032',
                        'product_name' => 'Tiny Image',
                        'image_front_url' => 'https://images.openfoodfacts.org/images/products/885/020/601/1032/tiny.jpg',
                    ],
                    [
                        'code' => '8850206011049',
                        'product_name' => 'Icon Placeholder',
                        'image_front_url' => 'https://world.openfoodfacts.org/images/icons/dist/packaging.svg',
                    ],
                ],
            ], 200),
            'https://images.openfoodfacts.org/images/products/885/020/601/1025/front_en.1.400.jpg' => Http::response(
                $validJpg,
                200,
                ['Content-Type' => 'image/jpeg'],
            ),
            'https://images.openfoodfacts.org/images/products/885/020/601/1032/tiny.jpg' => Http::response(
                str_repeat('a', 1200),
                200,
                ['Content-Type' => 'image/jpeg'],
            ),
        ]);

        $this->artisan('erp:import-barcode-images', ['--sleep' => '0'])
            ->assertExitCode(0);

        $hero = DB::table('erp_products')->where('erp_product_code', '208226')->value('image_url');
        $this->assertSame('/storage/products/hero/existing.webp', $hero);

        $importedUrl = DB::table('erp_products')->where('erp_product_code', '206001')->value('image_url');
        $this->assertNotNull($importedUrl);
        $this->assertStringStartsWith('/storage/products/'.hash('sha256', '206001').'/', $importedUrl);
        $this->assertStringEndsWith('.webp', $importedUrl);

        $relPath = ltrim(substr($importedUrl, strlen('/storage/')), '/');
        Storage::disk('public')->assertExists($relPath);
        $outImg = imagecreatefromstring(Storage::disk('public')->get($relPath));
        $this->assertNotFalse($outImg);
        $this->assertSame(600, imagesx($outImg));
        $this->assertSame(600, imagesy($outImg));

        $this->assertNull(DB::table('erp_products')->where('erp_product_code', '206002')->value('image_url'));
        $this->assertNull(DB::table('erp_products')->where('erp_product_code', '206003')->value('image_url'));
        $this->assertNull(DB::table('erp_products')->where('erp_product_code', '104001')->value('image_url'));

        // Repeatable second run skips already-imaged 206001 cleanly
        $this->artisan('erp:import-barcode-images', ['--sleep' => '0'])
            ->assertExitCode(0);
        $this->assertSame($importedUrl, DB::table('erp_products')->where('erp_product_code', '206001')->value('image_url'));
    }

    public function test_command_falls_back_to_search_endpoint_when_v2_returns_503(): void
    {
        Storage::fake('public');
        $validJpg = $this->makeValidTestJpeg(400, 400);

        $this->seedProduct('301023', 'เครื่องดื่ม', 'น้ำดื่มคริสตัล', null);
        $this->seedPrice('301023', '8851952150174', 1);

        Http::fake([
            'https://world.openfoodfacts.org/api/v2/search*' => Http::response('Temporarily unavailable', 503),
            'https://search.openfoodfacts.org/search*' => Http::response([
                'count' => 1,
                'hits' => [
                    [
                        'code' => '8851952150174',
                        'product_name' => 'Crystal Drinking Water',
                        'image_front_url' => 'https://images.openfoodfacts.org/images/products/885/195/215/0174/front_th.3.400.jpg',
                    ],
                ],
            ], 200),
            'https://images.openfoodfacts.org/images/products/885/195/215/0174/front_th.3.400.jpg' => Http::response(
                $validJpg,
                200,
                ['Content-Type' => 'image/jpeg'],
            ),
        ]);

        $this->artisan('erp:import-barcode-images', ['--sleep' => '0'])
            ->assertExitCode(0);

        $importedUrl = DB::table('erp_products')->where('erp_product_code', '301023')->value('image_url');
        $this->assertNotNull($importedUrl);
        $this->assertStringEndsWith('.webp', $importedUrl);
    }

    public function test_command_skips_low_information_gray_placeholder_even_when_source_exceeds_min_bytes(): void
    {
        Storage::fake('public');

        $placeholderImg = imagecreatetruecolor(600, 420);
        $bg = imagecolorallocate($placeholderImg, 246, 246, 246);
        $mountain = imagecolorallocate($placeholderImg, 212, 212, 212);
        imagefill($placeholderImg, 0, 0, $bg);
        imagefilledpolygon($placeholderImg, [60, 380, 230, 80, 410, 380], $mountain);
        imagefilledpolygon($placeholderImg, [290, 380, 420, 150, 550, 380], $mountain);
        ob_start();
        imagejpeg($placeholderImg, null, 100);
        $grayPlaceholderJpg = (string) ob_get_clean();
        $this->assertGreaterThanOrEqual(2500, strlen($grayPlaceholderJpg));

        $this->seedProduct('302030', 'เบเกอรี่', 'อลาวรี่ เนยแท้ชนิดจืด 90g.', null);
        $this->seedPrice('302030', '8850332162999', 1);

        Http::fake([
            'https://world.openfoodfacts.org/api/v2/search*' => Http::response([
                'products' => [
                    [
                        'code' => '8850332162999',
                        'product_name' => 'Gray Placeholder',
                        'image_front_url' => 'https://images.openfoodfacts.org/images/products/885/033/216/2999/front_en.1.400.jpg',
                    ],
                ],
            ], 200),
            'https://images.openfoodfacts.org/images/products/885/033/216/2999/front_en.1.400.jpg' => Http::response(
                $grayPlaceholderJpg,
                200,
                ['Content-Type' => 'image/jpeg'],
            ),
        ]);

        $this->artisan('erp:import-barcode-images', ['--sleep' => '0'])
            ->assertExitCode(0);

        $this->assertNull(DB::table('erp_products')->where('erp_product_code', '302030')->value('image_url'));
        $this->assertSame([], Storage::disk('public')->allFiles('products'));
    }

    private function seedProduct(string $sku, string $category, string $name, ?string $imageUrl): void
    {
        DB::table('erp_products')->insert([
            'source_system' => 'BPLUS',
            'erp_product_code' => $sku,
            'product_name' => $name,
            'category_name' => $category,
            'image_url' => $imageUrl,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedPrice(string $sku, string $goodsCode, float $unitQty): void
    {
        DB::table('erp_product_prices')->insert([
            'source_system' => 'BPLUS',
            'price_book_code' => '0',
            'erp_price_key' => $sku.'-'.$goodsCode,
            'erp_product_code' => $sku,
            'goods_code' => $goodsCode,
            'product_name' => 'Test '.$sku,
            'unit' => 'ชิ้น',
            'price' => 25.00,
            'unit_qty' => $unitQty,
        ]);
    }

    private function makeValidTestJpeg(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y += 8) {
            for ($x = 0; $x < $width; $x += 8) {
                $color = imagecolorallocate($img, ($x * 3) % 255, ($y * 5) % 255, (($x + $y) * 2) % 255);
                imagefilledrectangle($img, $x, $y, min($width - 1, $x + 7), min($height - 1, $y + 7), $color);
            }
        }
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }
}
