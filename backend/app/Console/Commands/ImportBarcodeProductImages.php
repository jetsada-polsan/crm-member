<?php

namespace App\Console\Commands;

use App\Modules\ERPIntegration\SalesRules;
use App\Services\ProductImageNormalizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

#[Signature('erp:import-barcode-images
    {--limit=0 : Maximum candidate SKUs to process (0 = all)}
    {--batch-size=25 : Barcodes per Open Food Facts search call (1..25)}
    {--sleep=6.5 : Minimum seconds between search API requests (min 6.5 outside tests)}
    {--include-non-food : Also include non-food categories with 885 barcodes}
    {--categories=* : Limit import to specific category_name values}
    {--dry-run : Query and validate images without saving files or updating DB}')]
#[Description('Import and normalize missing product cover images from Open Food Facts by retail GS1 barcode')]
class ImportBarcodeProductImages extends Command
{
    public const HERO_SKUS = ['208226', '208231', '208232', '208091', '104117', '104185', '206227'];

    public const PRIORITY_CATEGORIES = [
        'เครื่องปรุงรส',
        'เครื่องดื่ม',
        'ของกินเล่น',
        'เส้น',
        'เบเกอรี่',
        'น้ำจิ้ม',
        'ไอศครีม',
        'ขนม ลูกอม',
    ];

    public const NON_FOOD_CATEGORIES = [
        'Packing/บรรจุภัณฑ์',
        'อุปโภค',
    ];

    public const SEARCH_V2_ENDPOINT = 'https://world.openfoodfacts.org/api/v2/search';

    public const SEARCH_SAL_ENDPOINT = 'https://search.openfoodfacts.org/search';

    private const USER_AGENT = 'POPSTAR-CRM/1.0';

    private const SEARCH_FIELDS = 'code,product_name,brands,image_front_url,image_url';

    private const MIN_IMAGE_BYTES = 2500;

    private const MAX_SEARCH_RETRIES = 3;

    private ?float $lastSearchEndedAt = null;

    public function handle(ProductImageNormalizer $normalizer): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $batchSize = max(1, min(25, (int) $this->option('batch-size')));
        $requestedSleep = (float) $this->option('sleep');
        $sleepSeconds = app()->runningUnitTests() ? max(0.0, $requestedSleep) : max(6.5, $requestedSleep);
        $includeNonFood = (bool) $this->option('include-non-food');
        $filterCategories = array_values(array_filter(array_map('trim', (array) $this->option('categories'))));
        $dryRun = (bool) $this->option('dry-run');

        $candidates = $this->collectCandidates($includeNonFood, $filterCategories, $limit);
        $totalCandidates = count($candidates);

        if ($totalCandidates === 0) {
            $this->info('No active SKUs with empty image_url and eligible retail barcodes found.');

            return self::SUCCESS;
        }

        $batches = array_chunk($candidates, $batchSize);
        $totalBatches = count($batches);
        $this->info(sprintf(
            'Found %d candidate SKUs (%d search batches of <=%d barcodes, sleep=%.1fs%s).',
            $totalCandidates,
            $totalBatches,
            $batchSize,
            $sleepSeconds,
            $dryRun ? ', dry-run' : '',
        ));

        $activeMode = 'v2';
        $stats = [
            'candidates' => $totalCandidates,
            'batches' => $totalBatches,
            'matched_off' => 0,
            'imported' => 0,
            'skipped_no_image' => 0,
            'skipped_invalid_image' => 0,
            'bytes_written' => 0,
        ];

        $disk = Storage::disk('public');

        foreach ($batches as $batchIdx => $batch) {
            $barcodeToCandidate = [];
            foreach ($batch as $candidate) {
                $barcodeToCandidate[$candidate['barcode']] = $candidate;
            }

            try {
                $offHits = $this->querySearchBatch(array_keys($barcodeToCandidate), $sleepSeconds, $activeMode);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $stats['matched_off'] += count($offHits);

            foreach ($offHits as $barcode => $hit) {
                $candidate = $barcodeToCandidate[$barcode] ?? null;
                if ($candidate === null) {
                    continue;
                }

                $imageUrl = $this->selectCandidateImageUrl($hit);
                if ($imageUrl === null) {
                    $stats['skipped_no_image']++;

                    continue;
                }

                $normalized = $this->downloadAndNormalizeImage($imageUrl, $normalizer);
                if ($normalized === null) {
                    $stats['skipped_invalid_image']++;

                    continue;
                }

                if ($dryRun) {
                    $stats['imported']++;
                    $stats['bytes_written'] += $normalized['size_bytes'];

                    continue;
                }

                $savedBytes = $this->persistProductImage($disk, $candidate, $normalized);
                if ($savedBytes > 0) {
                    $stats['imported']++;
                    $stats['bytes_written'] += $savedBytes;
                }
            }

            if (($batchIdx + 1) % 5 === 0 || ($batchIdx + 1) === $totalBatches) {
                $this->line(sprintf(
                    '[%d/%d] mode=%s matched=%d imported=%d invalid=%d size=%.1fKB',
                    $batchIdx + 1,
                    $totalBatches,
                    $activeMode,
                    $stats['matched_off'],
                    $stats['imported'],
                    $stats['skipped_invalid_image'],
                    $stats['bytes_written'] / 1024,
                ));
            }
        }

        if (! $dryRun && $stats['imported'] > 0) {
            SalesRules::invalidateCache('products');
        }

        $this->info(sprintf(
            'Done: candidates=%d matched_off=%d imported=%d skipped_no_img=%d skipped_invalid=%d total_webp=%.2fMB',
            $stats['candidates'],
            $stats['matched_off'],
            $stats['imported'],
            $stats['skipped_no_image'],
            $stats['skipped_invalid_image'],
            $stats['bytes_written'] / 1048576,
        ));

        return self::SUCCESS;
    }

    /**
     * Normalize a raw price-book barcode and reject Bplus internal codes.
     */
    public static function normalizeRetailBarcode(string $rawCode, string $erpProductCode): ?string
    {
        $code = trim($rawCode);
        if (! preg_match('/^\d{8,14}$/', $code)) {
            return null;
        }

        // Exclude Bplus internal zero-padded barcodes and weigh-scale 2xx barcodes.
        if (preg_match('/^00000/', $code) || preg_match('/^2\d{12}$/', $code)) {
            return null;
        }

        if (preg_match('/^100000\d{7}$/', $code)) {
            return null;
        }

        if ($erpProductCode !== '' && str_starts_with($code, $erpProductCode.'00000')) {
            return null;
        }

        // Unwrap 14-digit GTIN-14 leading 0 around Thai GS1 885 EAN-13.
        if (strlen($code) === 14 && preg_match('/^0(885\d{10})$/', $code, $matches)) {
            return $matches[1];
        }

        return $code;
    }

    /**
     * Gather active price-book='0' SKUs missing cover photos with prioritized first valid retail barcodes.
     *
     * @param  array<int, string>  $filterCategories
     * @return array<int, array{product_id: int, sku: string, category_name: string, product_name: string, barcode: string, priority: bool, is_885: bool}>
     */
    private function collectCandidates(bool $includeNonFood, array $filterCategories, int $limit): array
    {
        $query = DB::table('erp_product_prices as pp')
            ->join('erp_products as p', function ($join): void {
                $join->on('p.source_system', '=', 'pp.source_system')
                    ->on('p.erp_product_code', '=', 'pp.erp_product_code');
            })
            ->where('pp.source_system', 'BPLUS')
            ->where('pp.price_book_code', '0')
            ->whereNotIn('pp.erp_product_code', self::HERO_SKUS)
            ->where(function ($q): void {
                $q->whereNull('p.image_url')->orWhere('p.image_url', '');
            })
            ->orderByRaw('COALESCE(pp.unit_qty, 999999) ASC')
            ->orderBy('pp.price')
            ->orderBy('pp.goods_code');

        if ($filterCategories !== []) {
            $query->whereIn('p.category_name', $filterCategories);
        }

        $rows = $query->get([
            'p.id as product_id',
            'p.erp_product_code',
            'p.product_name',
            'p.category_name',
            'pp.goods_code',
            'pp.unit_qty',
        ]);

        $bySku = [];
        foreach ($rows as $row) {
            $sku = (string) $row->erp_product_code;
            $category = trim((string) ($row->category_name ?? ''));
            $isPriority = in_array($category, self::PRIORITY_CATEGORIES, true);
            $isNonFood = in_array($category, self::NON_FOOD_CATEGORIES, true);

            if ($isNonFood && ! $includeNonFood && $filterCategories === []) {
                continue;
            }

            $barcode = self::normalizeRetailBarcode((string) ($row->goods_code ?? ''), $sku);
            if ($barcode === null) {
                continue;
            }

            $is885 = (bool) preg_match('/^885\d{10}$/', $barcode);
            if (! $isPriority && ! $is885) {
                continue;
            }

            $score = ($is885 ? 20 : 0) + (strlen($barcode) <= 13 ? 10 : 0);
            if (! isset($bySku[$sku]) || $score > $bySku[$sku]['_score']) {
                $bySku[$sku] = [
                    'product_id' => (int) $row->product_id,
                    'sku' => $sku,
                    'category_name' => $category,
                    'product_name' => (string) $row->product_name,
                    'barcode' => $barcode,
                    'priority' => $isPriority,
                    'is_885' => $is885,
                    '_score' => $score,
                ];
            }
        }

        $candidates = array_values($bySku);
        usort($candidates, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $a['priority'] ? -1 : 1;
            }

            return strcmp($a['sku'], $b['sku']);
        });

        foreach ($candidates as &$candidate) {
            unset($candidate['_score']);
        }
        unset($candidate);

        if ($limit > 0) {
            return array_slice($candidates, 0, $limit);
        }

        return $candidates;
    }

    /**
     * Query Open Food Facts search API with strict inter-request rate limiting and backoff.
     *
     * @param  array<int, string>  $barcodes
     * @return array<string, array<string, mixed>>
     */
    private function querySearchBatch(array $barcodes, float $sleepSeconds, string &$activeMode): array
    {
        for ($attempt = 1; $attempt <= self::MAX_SEARCH_RETRIES; $attempt++) {
            $this->respectSearchCooldown($sleepSeconds);

            $response = $this->sendSearchRequest($barcodes, $activeMode);
            $this->lastSearchEndedAt = microtime(true);

            $status = $response->status();
            $body = $response->body();

            if ($this->isCaptchaOrChallenge($status, $body)) {
                throw new RuntimeException("Blocked by anti-bot/CAPTCHA challenge (HTTP {$status}); aborting cleanly.");
            }

            if ($status === 200) {
                $payload = $response->json();
                if (! is_array($payload)) {
                    return [];
                }

                $items = $activeMode === 'v2'
                    ? ($payload['products'] ?? [])
                    : ($payload['hits'] ?? []);

                if (! is_array($items)) {
                    return [];
                }

                return $this->indexSearchHits($items);
            }

            if ($status === 429 || $status === 503) {
                if ($activeMode === 'v2' && $status === 503 && $attempt >= 2) {
                    $this->warn('world.openfoodfacts.org/api/v2/search returned 503; switching to search.openfoodfacts.org/search.');
                    $activeMode = 'sal';
                    $attempt = 0;

                    continue;
                }

                $backoff = $this->computeBackoffSeconds($response, $sleepSeconds, $attempt);
                $this->warn("OFF {$activeMode} HTTP {$status} (attempt {$attempt}); backing off {$backoff}s.");
                $this->sleepSeconds($backoff);

                continue;
            }

            $this->warn("OFF {$activeMode} returned unexpected HTTP {$status}; skipping batch.");

            return [];
        }

        throw new RuntimeException('Open Food Facts search failed after maximum retries (429/503).');
    }

    /**
     * @param  array<int, string>  $barcodes
     */
    private function sendSearchRequest(array $barcodes, string $mode): Response
    {
        $client = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'application/json',
        ])->timeout(20);

        if ($mode === 'v2') {
            return $client->get(self::SEARCH_V2_ENDPOINT, [
                'code' => implode(',', $barcodes),
                'page_size' => 25,
                'fields' => self::SEARCH_FIELDS,
            ]);
        }

        return $client->get(self::SEARCH_SAL_ENDPOINT, [
            'q' => 'code:('.implode(' OR ', $barcodes).')',
            'page_size' => 25,
            'fields' => self::SEARCH_FIELDS,
        ]);
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<string, array<string, mixed>>
     */
    private function indexSearchHits(array $items): array
    {
        $indexed = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $code = trim((string) ($item['code'] ?? ''));
            if (strlen($code) === 14 && preg_match('/^0(885\d{10})$/', $code, $m)) {
                $code = $m[1];
            }
            if ($code === '' || isset($indexed[$code])) {
                continue;
            }
            $indexed[$code] = $item;
        }

        return $indexed;
    }

    /**
     * @param  array<string, mixed>  $hit
     */
    private function selectCandidateImageUrl(array $hit): ?string
    {
        foreach (['image_front_url', 'image_url'] as $field) {
            $url = trim((string) ($hit[$field] ?? ''));
            if ($url !== '' && $this->isValidCandidateImageUrl($url)) {
                return $url;
            }
        }

        return null;
    }

    private function isValidCandidateImageUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $lower = strtolower($url);
        foreach (['/images/icons/', 'invalid', 'placeholder', 'missing', 'default', 'no-image', 'not-found', '.svg'] as $bad) {
            if (str_contains($lower, $bad)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{bytes: string, width: int, height: int, source_width: int, source_height: int, source_mime: string, size_bytes: int}|null
     */
    private function downloadAndNormalizeImage(string $url, ProductImageNormalizer $normalizer): ?array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
            ])->timeout(15)->get($url);
        } catch (Throwable) {
            return null;
        }

        if ($response->status() !== 200) {
            return null;
        }

        $contentType = strtolower((string) $response->header('Content-Type'));
        if ($contentType !== '' && (! str_starts_with($contentType, 'image/') || str_contains($contentType, 'svg'))) {
            return null;
        }

        $rawBytes = $response->body();
        if (strlen($rawBytes) < self::MIN_IMAGE_BYTES) {
            return null;
        }

        try {
            $normalized = $normalizer->normalizeRetailFromBytes($rawBytes);
        } catch (Throwable) {
            return null;
        }

        if ($normalizer->isLikelyPlaceholder($normalized['bytes'])) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param  array{product_id: int, sku: string}  $candidate
     * @param  array{bytes: string, size_bytes: int}  $normalized
     */
    private function persistProductImage($disk, array $candidate, array $normalized): int
    {
        $sku = $candidate['sku'];
        $safeSku = preg_replace('/[^a-z0-9_-]+/i', '_', $sku) ?: 'sku';
        $hash16 = substr(hash('sha256', $normalized['bytes']), 0, 16);
        $relPath = 'products/'.hash('sha256', $sku).'/'.$safeSku.'_off_'.$hash16.'.webp';

        if (! $disk->put($relPath, $normalized['bytes'])) {
            return 0;
        }

        $updated = DB::table('erp_products')
            ->where('id', $candidate['product_id'])
            ->whereNotIn('erp_product_code', self::HERO_SKUS)
            ->where(function ($q): void {
                $q->whereNull('image_url')->orWhere('image_url', '');
            })
            ->update([
                'image_url' => '/storage/'.$relPath,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            $disk->delete($relPath);

            return 0;
        }

        return $normalized['size_bytes'];
    }

    private function respectSearchCooldown(float $sleepSeconds): void
    {
        if ($sleepSeconds <= 0 || $this->lastSearchEndedAt === null) {
            return;
        }

        $elapsed = microtime(true) - $this->lastSearchEndedAt;
        $remaining = $sleepSeconds - $elapsed;
        if ($remaining > 0) {
            $this->sleepSeconds($remaining);
        }
    }

    private function computeBackoffSeconds(Response $response, float $sleepSeconds, int $attempt): float
    {
        if ($sleepSeconds <= 0.0 && app()->runningUnitTests()) {
            return 0.0;
        }

        $retryAfter = trim((string) $response->header('Retry-After'));
        if ($retryAfter !== '' && ctype_digit($retryAfter)) {
            return max($sleepSeconds, min(60.0, (float) $retryAfter));
        }

        return min(60.0, max($sleepSeconds, 5.0 * (2 ** $attempt)));
    }

    private function sleepSeconds(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        usleep((int) ceil($seconds * 1_000_000));
    }

    private function isCaptchaOrChallenge(int $status, string $body): bool
    {
        if ($status === 403) {
            return true;
        }

        $lower = strtolower($body);
        foreach (['cf-turnstile', 'g-recaptcha', 'hcaptcha', 'verify you are human', 'just a moment...'] as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }
}
