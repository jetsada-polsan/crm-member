<?php

declare(strict_types=1);

/**
 * Re-read Bplus invoices changed since a date. This is a targeted correction pass
 * for status/amount/salesperson/customer edits to older 2026 documents; it does not
 * reset or advance the normal invoice cursor and never writes to Bplus.
 */
$pagesPerRun = 10;
$pageLimit = 100;
$sinceDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok')))
    ->modify('-7 days')->format('Y-m-d');

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help') {
        echo "Usage: php reconcile-invoice-updates.php [--since=YYYY-MM-DD] [--pages=1..500] [--limit=100..500]\n";
        echo "Re-reads documents dated from 2026-01-01 that Bplus says were updated since midnight of the selected date.\n";
        exit(0);
    }
    if (preg_match('/^--pages=(\d+)$/', $argument, $matches) && (int) $matches[1] >= 1 && (int) $matches[1] <= 500) {
        $pagesPerRun = (int) $matches[1];
        continue;
    }
    if (preg_match('/^--limit=(\d+)$/', $argument, $matches) && (int) $matches[1] >= 100 && (int) $matches[1] <= 500) {
        $pageLimit = (int) $matches[1];
        continue;
    }
    if (preg_match('/^--since=(\d{4}-\d{2}-\d{2})$/', $argument, $matches)) {
        $sinceDate = $matches[1];
        continue;
    }
    fwrite(STDERR, "Invalid option. Use --since=YYYY-MM-DD, --pages=1..500, --limit=100..500, or --help.\n");
    exit(1);
}

$parsedSince = DateTimeImmutable::createFromFormat('!Y-m-d', $sinceDate, new DateTimeZone('Asia/Bangkok'));
if (! $parsedSince || $parsedSince->format('Y-m-d') !== $sinceDate || $sinceDate < '2026-01-01') {
    fwrite(STDERR, "The since date must be a valid date on or after 2026-01-01.\n");
    exit(1);
}

$backend = dirname(__DIR__).DIRECTORY_SEPARATOR.'backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_time_limit(0);

$storage = $backend.'/storage/app';
$lock = fopen($storage.'/invoice-updates-reconcile.lock', 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "An invoice update reconciliation is already running or its lock cannot be opened.\n");
    exit(1);
}

$checkpoint = $storage.'/invoice-updates-'.str_replace('-', '', $sinceDate).'.json';
$saved = is_file($checkpoint) ? json_decode((string) file_get_contents($checkpoint), true) : null;
if (is_file($checkpoint) && (! is_array($saved) || ! isset($saved['cursor'], $saved['pages'], $saved['fetched'], $saved['completed']))) {
    fwrite(STDERR, "Checkpoint is unreadable. Sync stopped to avoid restarting unexpectedly.\n");
    exit(1);
}
if ($saved['completed'] ?? false) {
    echo "This update reconciliation is already complete for {$sinceDate}.\n";
    exit(0);
}

$cursor = max(0, (int) ($saved['cursor'] ?? 0));
$pages = (int) ($saved['pages'] ?? 0);
$total = (int) ($saved['fetched'] ?? 0);
$pagesThisRun = 0;
$modifiedSince = $sinceDate.' 00:00:00';
$admin = App\Models\StaffUser::query()
    ->whereIn('role', ['admin', 'manager'])
    ->where('is_active', true)
    ->orderBy('id')
    ->firstOrFail();
Illuminate\Support\Facades\Auth::guard('staff')->setUser($admin);

echo "Resuming updated-document scan from DI_KEY {$cursor}; changed since {$modifiedSince}. Up to {$pagesPerRun} pages of {$pageLimit} invoices this run.\n";
while (true) {
    $request = Illuminate\Http\Request::create('/', 'POST', [
        'limit' => $pageLimit,
        'after_key' => $cursor,
        'modified_since' => $modifiedSince,
    ]);
    $response = $app->make(App\Modules\ERPIntegration\ErpLocalSyncController::class)
        ->syncKind($request, 'invoices');
    $data = $response->getData(true);
    if (! ($data['ok'] ?? false)) {
        fwrite(STDERR, 'Sync stopped: '.($data['error'] ?? 'unknown error').PHP_EOL);
        exit(1);
    }

    $next = (int) ($data['next_cursor'] ?? $cursor);
    if (($data['has_more'] ?? false) && $next <= $cursor) {
        fwrite(STDERR, "Sync stopped: cursor did not advance.\n");
        exit(1);
    }
    $cursor = $next;
    $pages++;
    $pagesThisRun++;
    $total += (int) ($data['fetched'] ?? 0);
    file_put_contents($checkpoint, json_encode([
        'since' => $sinceDate,
        'cursor' => $cursor,
        'pages' => $pages,
        'fetched' => $total,
        'completed' => ! ($data['has_more'] ?? false),
        'updated_at' => date(DATE_ATOM),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    echo "pages={$pages} refreshed={$total} inserted=".($data['inserted'] ?? 0)." updated=".($data['updated'] ?? 0)." cursor={$cursor}\n";
    if (function_exists('ob_flush')) {
        @ob_flush();
    }
    flush();

    if (! ($data['has_more'] ?? false)) {
        echo "Changed-invoice reconciliation complete. Bplus remains read-only.\n";
        break;
    }
    if ($pagesThisRun >= $pagesPerRun) {
        echo "This run is complete. Run the same command again to continue from the checkpoint.\n";
        break;
    }
    gc_collect_cycles();
}
