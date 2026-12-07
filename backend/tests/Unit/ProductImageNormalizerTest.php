<?php

namespace Tests\Unit;

use App\Services\ProductImageNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ProductImageNormalizerTest extends TestCase
{
    private ProductImageNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new ProductImageNormalizer;
    }

    public function test_normalizes_tall_png_with_transparency_onto_white_square_webp_without_cropping(): void
    {
        $w = 180;
        $h = 360;
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
        $red = imagecolorallocatealpha($img, 210, 40, 30, 0);
        imagefilledrectangle($img, 30, 10, 149, 349, $red);

        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();

        $result = $this->normalizer->normalizeRetailFromBytes($pngBytes);

        $this->assertSame(600, $result['width']);
        $this->assertSame(600, $result['height']);
        $this->assertSame(180, $result['source_width']);
        $this->assertSame(360, $result['source_height']);
        $this->assertSame('image/png', $result['source_mime']);
        $this->assertGreaterThan(100, $result['size_bytes']);

        $out = imagecreatefromstring($result['bytes']);
        $this->assertNotFalse($out);
        $this->assertSame(600, imagesx($out));
        $this->assertSame(600, imagesy($out));

        // Top-left padding corner & side canvas should be pure #ffffff
        $cornerRgb = imagecolorat($out, 5, 5);
        $this->assertSame([255, 255, 255], [($cornerRgb >> 16) & 0xFF, ($cornerRgb >> 8) & 0xFF, $cornerRgb & 0xFF]);

        $leftCanvasRgb = imagecolorat($out, 80, 300);
        $this->assertSame([255, 255, 255], [($leftCanvasRgb >> 16) & 0xFF, ($leftCanvasRgb >> 8) & 0xFF, $leftCanvasRgb & 0xFF]);

        // Center should preserve the red bottle region
        $centerRgb = imagecolorat($out, 300, 300);
        $this->assertGreaterThan(170, ($centerRgb >> 16) & 0xFF);
        $this->assertLessThan(80, ($centerRgb >> 8) & 0xFF);
    }

    public function test_normalizes_hero_preset_to_800x800_webp(): void
    {
        $img = imagecreatetruecolor(1024, 1024);
        $blue = imagecolorallocate($img, 30, 90, 200);
        imagefill($img, 0, 0, $blue);
        ob_start();
        imagejpeg($img, null, 90);
        $jpgBytes = (string) ob_get_clean();

        $result = $this->normalizer->normalizeHeroFromBytes($jpgBytes);

        $this->assertSame(800, $result['width']);
        $this->assertSame(800, $result['height']);
        $this->assertSame('image/jpeg', $result['source_mime']);

        $out = imagecreatefromstring($result['bytes']);
        $this->assertNotFalse($out);
        $this->assertSame(800, imagesx($out));
        $this->assertSame(800, imagesy($out));

        // Outer 4% padding (32px) should be white
        $padRgb = imagecolorat($out, 10, 10);
        $this->assertSame([255, 255, 255], [($padRgb >> 16) & 0xFF, ($padRgb >> 8) & 0xFF, $padRgb & 0xFF]);
    }

    public function test_rejects_empty_bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->normalizer->normalizeRetailFromBytes('');
    }

    public function test_rejects_too_small_image(): void
    {
        $img = imagecreatetruecolor(119, 200);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();

        $this->expectException(InvalidArgumentException::class);
        $this->normalizer->normalizeRetailFromBytes($bytes);
    }

    public function test_rejects_extreme_aspect_ratio(): void
    {
        $img = imagecreatetruecolor(500, 120);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();

        $this->expectException(InvalidArgumentException::class);
        $this->normalizer->normalizeRetailFromBytes($bytes);
    }

    public function test_detects_gray_low_contrast_placeholder_vs_colorful_product_photo(): void
    {
        $placeholder = imagecreatetruecolor(400, 300);
        $bg = imagecolorallocate($placeholder, 245, 245, 245);
        $gray = imagecolorallocate($placeholder, 214, 214, 214);
        imagefill($placeholder, 0, 0, $bg);
        imagefilledpolygon($placeholder, [40, 260, 160, 60, 280, 260], $gray);
        ob_start();
        imagejpeg($placeholder, null, 95);
        $placeholderNormalized = $this->normalizer->normalizeRetailFromBytes((string) ob_get_clean());
        $this->assertTrue($this->normalizer->isLikelyPlaceholder($placeholderNormalized['bytes']));

        $photo = imagecreatetruecolor(360, 360);
        for ($y = 0; $y < 360; $y += 6) {
            for ($x = 0; $x < 360; $x += 6) {
                $c = imagecolorallocate($photo, ($x * 5) % 255, ($y * 7) % 255, (($x + $y) * 3) % 255);
                imagefilledrectangle($photo, $x, $y, min(359, $x + 5), min(359, $y + 5), $c);
            }
        }
        ob_start();
        imagejpeg($photo, null, 90);
        $photoNormalized = $this->normalizer->normalizeRetailFromBytes((string) ob_get_clean());
        $this->assertFalse($this->normalizer->isLikelyPlaceholder($photoNormalized['bytes']));
    }
}
