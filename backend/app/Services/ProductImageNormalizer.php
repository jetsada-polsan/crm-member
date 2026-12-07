<?php

namespace App\Services;

use GdImage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Validates and normalizes product photos into padded square WebP assets on a #ffffff studio canvas.
 */
class ProductImageNormalizer
{
    public const HERO_SIZE = 800;

    public const HERO_QUALITY = 82;

    public const RETAIL_SIZE = 600;

    public const RETAIL_QUALITY = 80;

    public const MIN_DIMENSION = 120;

    public const MAX_ASPECT_RATIO = 3.5;

    public const DEFAULT_PADDING_RATIO = 0.04;

    public const MIN_RETAIL_WEBP_BYTES = 2500;

    private const MAX_SOURCE_DIMENSION = 12000;

    private const MAX_SOURCE_PIXELS = 60_000_000;

    /**
     * @var array<int, int>
     */
    private const ALLOWED_TYPES = [
        IMAGETYPE_JPEG,
        IMAGETYPE_PNG,
        IMAGETYPE_WEBP,
        IMAGETYPE_GIF,
    ];

    /**
     * Normalize a local image file to a square WebP payload.
     *
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}
     */
    public function normalizeFromFile(
        string $path,
        int $targetSize = self::RETAIL_SIZE,
        int $quality = self::RETAIL_QUALITY,
        float $paddingRatio = self::DEFAULT_PADDING_RATIO,
    ): array {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Image file does not exist or is unreadable: {$path}");
        }

        $rawBytes = @file_get_contents($path);
        if ($rawBytes === false) {
            throw new InvalidArgumentException("Failed to read image file: {$path}");
        }

        return $this->normalizeFromBytes($rawBytes, $targetSize, $quality, $paddingRatio);
    }

    /**
     * Normalize raw image bytes to a square #ffffff-padded WebP payload.
     *
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}
     */
    public function normalizeFromBytes(
        string $rawBytes,
        int $targetSize = self::RETAIL_SIZE,
        int $quality = self::RETAIL_QUALITY,
        float $paddingRatio = self::DEFAULT_PADDING_RATIO,
    ): array {
        $this->assertGdCapabilities();
        $this->assertTargetOptions($targetSize, $quality, $paddingRatio);

        if ($rawBytes === '') {
            throw new InvalidArgumentException('Image bytes cannot be empty.');
        }

        $info = @getimagesizefromstring($rawBytes);
        if (! is_array($info) || count($info) < 3) {
            throw new InvalidArgumentException('Image bytes are not a valid raster image.');
        }

        $rawWidth = (int) $info[0];
        $rawHeight = (int) $info[1];
        $imageType = (int) $info[2];

        if (! in_array($imageType, self::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported image format; expected JPEG, PNG, WebP, or GIF.');
        }

        if (
            $rawWidth <= 0
            || $rawHeight <= 0
            || $rawWidth > self::MAX_SOURCE_DIMENSION
            || $rawHeight > self::MAX_SOURCE_DIMENSION
            || ($rawWidth * $rawHeight) > self::MAX_SOURCE_PIXELS
        ) {
            throw new InvalidArgumentException('Image dimensions are out of safe bounds.');
        }

        $source = @imagecreatefromstring($rawBytes);
        if (! $source instanceof GdImage) {
            throw new InvalidArgumentException('Failed to decode image payload with GD.');
        }

        if ($imageType === IMAGETYPE_JPEG) {
            $source = $this->applyJpegExifOrientation($source, $rawBytes);
        }

        $srcW = imagesx($source);
        $srcH = imagesy($source);

        if ($srcW < self::MIN_DIMENSION || $srcH < self::MIN_DIMENSION) {
            throw new InvalidArgumentException(sprintf(
                'Image dimensions %dx%d are below minimum %dx%d.',
                $srcW,
                $srcH,
                self::MIN_DIMENSION,
                self::MIN_DIMENSION,
            ));
        }

        $aspectRatio = max($srcW / $srcH, $srcH / $srcW);
        if ($aspectRatio > self::MAX_ASPECT_RATIO) {
            throw new InvalidArgumentException(sprintf(
                'Image aspect ratio %.2f exceeds maximum %.2f.',
                $aspectRatio,
                self::MAX_ASPECT_RATIO,
            ));
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        $canvas = imagecreatetruecolor($targetSize, $targetSize);
        if (! $canvas instanceof GdImage) {
            throw new RuntimeException('Failed to allocate target GD canvas.');
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        if ($white === false) {
            throw new RuntimeException('Failed to allocate #ffffff canvas color.');
        }

        imagefilledrectangle($canvas, 0, 0, $targetSize - 1, $targetSize - 1, $white);
        imagealphablending($canvas, true);

        $padPx = (int) round($targetSize * $paddingRatio);
        $innerBox = max(1, $targetSize - (2 * $padPx));
        $scale = min($innerBox / $srcW, $innerBox / $srcH);
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));
        $dstX = (int) floor(($targetSize - $dstW) / 2);
        $dstY = (int) floor(($targetSize - $dstH) / 2);

        if (! imagecopyresampled($canvas, $source, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH)) {
            throw new RuntimeException('Failed to resample image onto studio canvas.');
        }

        ob_start();
        $encoded = @imagewebp($canvas, null, $quality);
        $webpBytes = (string) ob_get_clean();

        if (! $encoded || strlen($webpBytes) < 16 || ! str_starts_with($webpBytes, 'RIFF') || substr($webpBytes, 8, 4) !== 'WEBP') {
            throw new RuntimeException('Failed to encode valid WebP image.');
        }

        return [
            'bytes' => $webpBytes,
            'width' => $targetSize,
            'height' => $targetSize,
            'source_width' => $srcW,
            'source_height' => $srcH,
            'source_mime' => (string) ($info['mime'] ?? image_type_to_mime_type($imageType)),
            'size_bytes' => strlen($webpBytes),
        ];
    }

    /**
     * Convenience preset for 800x800 quality=82 curated/uploaded hero images.
     *
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}
     */
    public function normalizeHeroFromFile(string $path): array
    {
        return $this->normalizeFromFile($path, self::HERO_SIZE, self::HERO_QUALITY, self::DEFAULT_PADDING_RATIO);
    }

    /**
     * Convenience preset for 800x800 quality=82 curated/uploaded hero image bytes.
     *
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}
     */
    public function normalizeHeroFromBytes(string $rawBytes): array
    {
        return $this->normalizeFromBytes($rawBytes, self::HERO_SIZE, self::HERO_QUALITY, self::DEFAULT_PADDING_RATIO);
    }

    /**
     * Convenience preset for 600x600 quality=80 barcode-imported retail images.
     *
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}
     */
    public function normalizeRetailFromBytes(string $rawBytes): array
    {
        return $this->normalizeFromBytes($rawBytes, self::RETAIL_SIZE, self::RETAIL_QUALITY, self::DEFAULT_PADDING_RATIO);
    }

    /**
     * Detect low-information placeholders (tiny WebP output or flat low-contrast grayscale icons).
     */
    public function isLikelyPlaceholder(string $webpBytes, int $minBytes = self::MIN_RETAIL_WEBP_BYTES): bool
    {
        $byteCount = strlen($webpBytes);
        if ($byteCount < $minBytes) {
            return true;
        }

        $image = @imagecreatefromstring($webpBytes);
        if (! $image instanceof GdImage) {
            return true;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $startX = (int) floor($width * 0.1);
        $endX = max($startX + 1, (int) ceil($width * 0.9));
        $startY = (int) floor($height * 0.1);
        $endY = max($startY + 1, (int) ceil($height * 0.9));
        $stepX = max(1, intdiv($endX - $startX, 60));
        $stepY = max(1, intdiv($endY - $startY, 60));

        $colored = 0;
        $total = 0;
        $lums = [];

        for ($y = $startY; $y < $endY; $y += $stepY) {
            for ($x = $startX; $x < $endX; $x += $stepX) {
                $rgb = imagecolorat($image, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                if ((max($r, $g, $b) - min($r, $g, $b)) > 12) {
                    $colored++;
                }
                $lums[] = (int) round(0.299 * $r + 0.587 * $g + 0.114 * $b);
                $total++;
            }
        }

        if ($total === 0) {
            return true;
        }

        $coloredPct = ($colored / $total) * 100.0;
        $uniqueLums = count(array_unique($lums));
        $lumSpan = max($lums) - min($lums);

        return $coloredPct < 0.5 && ($uniqueLums < 48 || $lumSpan < 60 || $byteCount < 4500);
    }

    private function applyJpegExifOrientation(GdImage $source, string $rawBytes): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $source;
        }

        $stream = @fopen('php://temp', 'rb+');
        if ($stream === false) {
            return $source;
        }

        try {
            fwrite($stream, $rawBytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
        } finally {
            fclose($stream);
        }

        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return match ($orientation) {
            2 => $this->flipImage($source, IMG_FLIP_HORIZONTAL),
            3 => $this->rotateImage($source, 180),
            4 => $this->flipImage($source, IMG_FLIP_VERTICAL),
            5 => $this->rotateImage($this->flipImage($source, IMG_FLIP_HORIZONTAL), 90),
            6 => $this->rotateImage($source, -90),
            7 => $this->rotateImage($this->flipImage($source, IMG_FLIP_HORIZONTAL), -90),
            8 => $this->rotateImage($source, 90),
            default => $source,
        };
    }

    private function flipImage(GdImage $image, int $mode): GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function rotateImage(GdImage $image, int $angle): GdImage
    {
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private function assertGdCapabilities(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            throw new RuntimeException('PHP GD extension with WebP support is required.');
        }
    }

    private function assertTargetOptions(int $targetSize, int $quality, float $paddingRatio): void
    {
        if ($targetSize < self::MIN_DIMENSION || $targetSize > 4096) {
            throw new InvalidArgumentException("Invalid target canvas size: {$targetSize}");
        }
        if ($quality < 1 || $quality > 100) {
            throw new InvalidArgumentException("Invalid WebP quality: {$quality}");
        }
        if ($paddingRatio < 0.0 || $paddingRatio >= 0.45) {
            throw new InvalidArgumentException("Invalid padding ratio: {$paddingRatio}");
        }
    }
}
