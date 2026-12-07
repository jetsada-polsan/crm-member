<?php

namespace App\Modules\ERPIntegration;

use App\Modules\CRM\CustomerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SyncController
{
    public function customers(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.erp_customer_code' => ['required', 'string', 'max:64'],
            'records.*.customer_name' => ['required', 'string', 'max:255'],
            'records.*.phone' => ['nullable', 'string', 'max:128'],
            'records.*.province' => ['nullable', 'string', 'max:120'],
            'records.*.address' => ['nullable', 'string', 'max:500'],
            'records.*.ar_enable' => ['nullable', 'string', 'max:8'],
            'records.*.salesperson_code' => ['nullable', 'string', 'max:64'],
            'records.*.salesperson_name' => ['nullable', 'string', 'max:120'],
            'records.*.route_code' => ['nullable', 'string', 'max:32'],
            'records.*.route_name' => ['nullable', 'string', 'max:120'],
            'records.*.credit_limit' => ['nullable', 'numeric'],
            'records.*.credit_term_days' => ['nullable', 'integer'],
            'records.*.tax_id' => ['nullable', 'string', 'max:32'],
        ]);

        return $this->applyBatch('customers', $data, function ($record, $source, $now) {
            ErpMirrorUpserter::upsertCustomer($source, $record, $now);
        });
    }

    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.erp_product_code' => ['required', 'string', 'max:64'],
            'records.*.product_name' => ['required', 'string', 'max:255'],
            'records.*.unit' => ['nullable', 'string', 'max:30'],
            'records.*.image_url' => ['nullable', 'string', 'max:2048'],
            'records.*.category_code' => ['nullable', 'string', 'max:32'],
            'records.*.category_name' => ['nullable', 'string', 'max:120'],
            'records.*.is_excluded_kpi' => ['nullable', 'boolean'],
        ]);

        return $this->applyBatch('products', $data, function ($record, $source, $now) {
            ErpMirrorUpserter::upsertProduct($source, $record, $now);
        });
    }

    public function prices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', Rule::in(['BPLUS'])],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'list', 'min:1', 'max:10000'],
            'records.*.price_key' => ['required', 'string', 'max:64', 'distinct:strict'],
            'records.*.sku' => ['required', 'string', 'max:64'],
            'records.*.goods' => ['required', 'string', 'max:64'],
            'records.*.name' => ['required', 'string', 'max:255'],
            'records.*.category' => ['nullable', 'string', 'max:120'],
            'records.*.unit' => ['nullable', 'string', 'max:60'],
            'records.*.unit_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'records.*.price' => ['required', 'numeric', 'min:0', 'max:99999999999999.9999'],
        ]);

        return $this->applyBatch('prices', $data, function (array $records, string $source): void {
            $key = ['source_system' => $source, 'price_book_code' => '0'];
            $snapshots = DB::table('erp_price_snapshots');
            $snapshots->insertOrIgnore($key + ['synced_at' => now(), 'row_count' => 0]);
            $snapshots->where($key)->lockForUpdate()->first();
            $prices = DB::table('erp_product_prices');
            $prices->where($key)->delete();

            foreach (array_chunk($records, 300) as $chunk) {
                $prices->insert(array_map(fn (array $record): array => $key + [
                    'erp_price_key' => $record['price_key'],
                    'erp_product_code' => $record['sku'],
                    'goods_code' => $record['goods'],
                    'product_name' => $record['name'],
                    'category_name' => $record['category'] ?? null,
                    'unit' => $record['unit'] ?? null,
                    'unit_qty' => $record['unit_qty'] ?? null,
                    'price' => $record['price'],
                ], $chunk));
            }

            $snapshots->where($key)->update(['synced_at' => now(), 'row_count' => count($records)]);
        }, snapshot: true);
    }

    public function invoices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.branch_code' => ['required', 'string', 'max:32'],
            'records.*.doc_type' => ['required', 'string', 'max:32'],
            'records.*.dt_properties' => ['nullable', 'integer'],
            'records.*.doc_category' => ['nullable', Rule::in(['sale', 'return', 'reservation', 'other'])],
            'records.*.di_key' => ['nullable', 'integer', 'min:1'],
            'records.*.invoice_no' => ['required', 'string', 'max:80'],
            'records.*.erp_customer_code' => ['required', 'string', 'max:64'],
            'records.*.salesperson_code' => ['nullable', 'string', 'max:32'],
            'records.*.salesperson_name' => ['nullable', 'string', 'max:120'],
            'records.*.sold_at' => ['required', 'date'],
            'records.*.before_vat_amount' => ['nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'records.*.vat_amount' => ['nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'records.*.gross_amount' => ['nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'records.*.net_amount' => ['required_without_all:records.*.before_vat_amount,records.*.gross_amount', 'nullable', 'numeric', 'between:-999999999999.99,999999999999.99'],
            'records.*.status' => ['required', Rule::in(['posted', 'cancelled', 'returned', 'reserved', 'draft'])],
            'records.*.items' => ['nullable', 'array', 'max:2000'],
            'records.*.items_complete' => ['nullable', 'boolean'],
            'records.*.items.*.line_no' => ['required_with:records.*.items', 'integer', 'min:1'],
            'records.*.items.*.erp_product_code' => ['required_with:records.*.items', 'string', 'max:64'],
            'records.*.items.*.product_name' => ['required_with:records.*.items', 'string', 'max:255'],
            'records.*.items.*.iccat_code' => ['nullable', 'string', 'max:32'],
            'records.*.items.*.iccat_name' => ['nullable', 'string', 'max:120'],
            'records.*.items.*.is_excluded_kpi' => ['nullable', 'boolean'],
            'records.*.items.*.qty' => ['required_with:records.*.items', 'numeric'],
            'records.*.items.*.unit_name' => ['nullable', 'string', 'max:60'],
            'records.*.items.*.unit_price' => ['nullable', 'numeric'],
            'records.*.items.*.before_vat_amount' => ['nullable', 'numeric'],
            'records.*.items.*.vat_amount' => ['nullable', 'numeric'],
            'records.*.items.*.gross_amount' => ['nullable', 'numeric'],
            'records.*.items.*.net_amount' => ['nullable', 'numeric'],
            'records.*.items.*.refer_trd_key' => ['nullable', 'string', 'max:64'],
            'records.*.items.*.refer_doc_ref' => ['nullable', 'string', 'max:80'],
        ]);

        foreach ($data['records'] as $index => $record) {
            if (filter_var($record['items_complete'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && ! array_key_exists('items', $record)) {
                throw ValidationException::withMessages([
                    "records.{$index}.items" => 'A complete invoice snapshot must include its items array.',
                ]);
            }
        }

        $maxDocumentKey = (int) collect($data['records'])->max('di_key');

        return $this->applyBatch('invoices', $data, function ($record, $source, $now) {
            ErpMirrorUpserter::upsertInvoiceWithItems($source, $record, $now);
        }, afterCommit: function () use ($data, $maxDocumentKey): void {
            self::advanceInvoiceCursor($data['source'], $maxDocumentKey);
        });
    }

    /**
     * Shared invoice cursor for both sync paths (LAN pull via Local Bridge and HTTPS push),
     * so neither path re-reads what the other already stored.
     */
    public function cursors(Request $request): JsonResponse
    {
        $source = (string) $request->query('source', config('popstar.erp_source_system', 'BPLUS'));
        $invoiceCursor = (int) (DB::table('erp_sync_cursors')->where('source_system', $source)
            ->where('kind', 'invoices')->value('cursor_value') ?? 0);

        return response()->json(['ok' => true, 'source' => $source, 'invoices' => $invoiceCursor]);
    }

    private static function advanceInvoiceCursor(string $source, int $documentKey): void
    {
        if ($documentKey <= 0) {
            return;
        }
        $now = now();
        DB::transaction(function () use ($source, $documentKey, $now): void {
            $current = DB::table('erp_sync_cursors')->where('source_system', $source)
                ->where('kind', 'invoices')->lockForUpdate()->value('cursor_value');
            if ($current !== null && (int) $current >= $documentKey) {
                return;
            }
            DB::table('erp_sync_cursors')->upsert(
                [['source_system' => $source, 'kind' => 'invoices', 'cursor_value' => $documentKey, 'created_at' => $now, 'updated_at' => $now]],
                ['source_system', 'kind'],
                ['cursor_value', 'updated_at']
            );
        });
    }

    public function salespersons(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.salesperson_code' => ['required', 'string', 'max:32'],
            'records.*.salesperson_name' => ['required', 'string', 'max:120'],
            'records.*.is_active' => ['nullable', 'boolean'],
            'records.*.line_code' => ['nullable', 'string', 'max:32'],
            'records.*.line_name' => ['nullable', 'string', 'max:120'],
            'records.*.team_code' => ['nullable', 'string', 'max:32'],
            'records.*.team_name' => ['nullable', 'string', 'max:120'],
            'records.*.area_code' => ['nullable', 'string', 'max:32'],
            'records.*.area_name' => ['nullable', 'string', 'max:120'],
            'records.*.remark' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->applyBatch('salespersons', $data, function ($record, $source, $now) {
            ErpMirrorUpserter::upsertSalesperson($source, $record, $now);
        }, afterCommit: function (): void {
            CustomerAccess::syncStaffFromErp();
        });
    }

    public function members(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'batch_id' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:250'],
            'records.*.member_code' => ['required', 'string', 'max:64'],
            'records.*.full_name' => ['required', 'string', 'max:255'],
            'records.*.title' => ['nullable', 'string', 'max:40'],
            'records.*.phone' => ['nullable', 'string', 'max:64'],
            'records.*.mobile_phone' => ['nullable', 'string', 'max:64'],
            'records.*.email' => ['nullable', 'string', 'max:180'],
            'records.*.address' => ['nullable', 'string', 'max:500'],
            'records.*.member_type_code' => ['nullable', 'string', 'max:32'],
            'records.*.member_type_name' => ['nullable', 'string', 'max:120'],
            'records.*.member_since' => ['nullable', 'date'],
            'records.*.member_expire' => ['nullable', 'date'],
            'records.*.erp_point_balance' => ['nullable', 'integer'],
            'records.*.erp_redeemed_total' => ['nullable', 'integer'],
            'records.*.erp_spent_total' => ['nullable', 'numeric'],
            'records.*.last_point_at' => ['nullable', 'date'],
        ]);

        return $this->applyBatch('members', $data, function ($record, $source, $now) {
            ErpMirrorUpserter::upsertMember($source, $record, $now);
        });
    }

    private function applyBatch(string $kind, array $data, callable $apply, ?callable $afterCommit = null, bool $snapshot = false): JsonResponse
    {
        $bodyHash = hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $already = false;
        DB::transaction(function () use ($kind, $data, $apply, $bodyHash, $snapshot, &$already) {
            if ($snapshot && DB::getDriverName() === 'pgsql') {
                DB::select('select pg_advisory_xact_lock(19012026, 0)');
            }
            $batch = DB::table('sync_batches')->where('source_system', $data['source'])->where('kind', $kind)
                ->where('batch_id', $data['batch_id'])->lockForUpdate()->first();
            if ($batch) {
                if (! hash_equals($batch->payload_sha256, $bodyHash)) {
                    abort(409, 'Batch ID already used for different payload');
                }
                $already = true;

                return;
            }
            $now = now();
            if ($snapshot) {
                $apply($data['records'], $data['source']);
            } else {
                foreach ($data['records'] as $record) {
                    $apply($record, $data['source'], $now);
                }
            }
            DB::table('sync_batches')->insert([
                'batch_id' => $data['batch_id'],
                'source_system' => $data['source'],
                'kind' => $kind,
                'payload_sha256' => $bodyHash,
                'record_count' => count($data['records']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }, 3);

        // A replay does not change data; a committed batch can update existing
        // rows without changing their IDs, so only matching analytics scopes are expired.
        if (! $already) {
            $cacheScope = match ($kind) {
                'customers', 'salespersons' => 'customers',
                'products', 'prices' => 'products',
                'invoices' => 'invoices',
                'members' => 'members',
                default => 'all',
            };
            SalesRules::invalidateCache($cacheScope);
            if (in_array($kind, ['customers', 'salespersons', 'invoices'], true)) {
                CustomerAccess::clearCache();
            }
        }

        $staffSync = null;
        if (! $already && $afterCommit !== null) {
            $afterCommit();
        }

        return response()->json([
            'ok' => true,
            'kind' => $kind,
            'received' => count($data['records']),
            'batch_id' => $data['batch_id'],
            'already_processed' => $already,
        ]);
    }
}
