<?php

namespace App\Modules\CRM;

use App\Modules\ERPIntegration\SalesRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Single rule for which ERP customers, reservations (ใบจอง), and invoices a staff user may see:
 * - Admins/managers/executives see everything in the system.
 * - Sales reps are scoped strictly by their Bplus salesperson_code:
 *   - Customers: ARFILE.AR_SLMNCODE = salesperson_code (plus unassigned '0'/blank debtors the rep has sold to).
 *   - Sales/Returns/Reservations: document salesperson_code (SLDETAIL / AROE_SLMN) = salesperson_code.
 *   Reservation doc_types (Bxx) identify delivery trucks/drivers and do NOT grant customer or sales access.
 */
final class CustomerAccess
{
    private static ?array $reservationMapMemo = null;

    /** @var list<int>|null */
    private static ?array $inactiveCustIdsMemo = null;

    /** @var array<string, list<int>> */
    private static array $unassignedCustIdsMemo = [];

    public static function clearCache(): void
    {
        self::$reservationMapMemo = null;
        self::$inactiveCustIdsMemo = null;
        self::$unassignedCustIdsMemo = [];
    }

    public const DEFAULT_EXECUTIVES = [
        ['slug' => 'sia', 'email' => 'sia@popstar.local', 'name' => 'เสี่ย (ผู้บริหารสูงสุด)', 'aliases' => ['เสี่ย', 'sia']],
        ['slug' => 'jae', 'email' => 'jae@popstar.local', 'name' => 'เจ๊ (ผู้บริหารสูงสุด)', 'aliases' => ['เจ๊', 'jae']],
        ['slug' => 'gm', 'email' => 'gm@popstar.local', 'name' => 'ผู้จัดการทั่วไป', 'aliases' => ['ผู้จัดการทั่วไป', 'gm']],
        ['slug' => 'wh-mgr', 'email' => 'wh-mgr@popstar.local', 'name' => 'ผู้จัดการคลัง', 'aliases' => ['ผู้จัดการคลัง', 'wh-mgr', 'wh']],
        ['slug' => 'branch-mgr', 'email' => 'branch-mgr@popstar.local', 'name' => 'ผู้จัดการสาขา', 'aliases' => ['ผู้จัดการสาขา', 'branch-mgr', 'branch']],
    ];

    public static function isManager(?object $user = null): bool
    {
        $u = $user ?? Auth::guard('staff')->user();

        return $u !== null && in_array($u->role, ['admin', 'manager', 'executive'], true);
    }

    public static function isAdmin(?object $user = null): bool
    {
        $u = $user ?? Auth::guard('staff')->user();

        return $u !== null && $u->role === 'admin';
    }

    public static function isReadOnlyExecutive(?object $user = null): bool
    {
        $u = $user ?? Auth::guard('staff')->user();

        return $u !== null && $u->role === 'executive';
    }

    /**
     * Discover reservation document types only when their salesperson mapping is unambiguous.
     *
     * @return array{doc_to_sp: array<string, string>, sp_to_docs: array<string, list<string>>, doc_to_name: array<string, string>, ambiguous_docs: list<string>}
     */
    public static function discoverReservationSalespersonMap(): array
    {
        if (! app()->runningUnitTests() && self::$reservationMapMemo !== null) {
            return self::$reservationMapMemo;
        }

        $compute = static function (): array {
            $rows = DB::table('erp_sales_invoices')
                ->where('dt_properties', 207)
                ->where('status', 'reserved')
                ->whereNotNull('doc_type')
                ->where('doc_type', '!=', '')
                ->whereNotNull('salesperson_code')
                ->where('salesperson_code', '!=', '')
                ->where('salesperson_code', '!=', '0')
                ->groupBy('doc_type', 'salesperson_code')
                ->select(
                    'doc_type',
                    'salesperson_code',
                    DB::raw('MAX(salesperson_name) as salesperson_name'),
                    DB::raw('COUNT(*) as doc_count')
                )
                ->orderBy('doc_type')
                ->orderByDesc('doc_count')
                ->get();

            $docToSp = [];
            $docToName = [];
            $spToDocs = [];
            $candidates = [];

            foreach ($rows as $row) {
                $doc = strtoupper(trim((string) $row->doc_type));
                $sp = trim((string) $row->salesperson_code);
                if ($doc === '' || $sp === '') {
                    continue;
                }
                $candidates[$doc][$sp] = [
                    'name' => trim((string) ($row->salesperson_name ?? '')),
                    'count' => (int) ($row->doc_count ?? 0),
                ];
            }
            $ambiguousDocs = [];
            foreach ($candidates as $doc => $salespeople) {
                $totalDocs = array_sum(array_column($salespeople, 'count'));
                $topSp = (string) array_key_first($salespeople);
                $topCount = (int) ($salespeople[$topSp]['count'] ?? 0);
                // A reservation doc_type belongs to a single salesperson when they own at least 80% of its bills
                // (tolerating rare 1-2 stray cross-keyed bills while rejecting genuinely shared doc types).
                $isClearOwner = count($salespeople) === 1 || ($totalDocs > 0 && ($topCount / $totalDocs) >= 0.80);
                if (! $isClearOwner) {
                    $ambiguousDocs[] = $doc;

                    continue;
                }
                $docToSp[$doc] = $topSp;
                $docToName[$doc] = $salespeople[$topSp]['name'];
                $spToDocs[$topSp][] = $doc;
            }

            return [
                'doc_to_sp' => $docToSp,
                'sp_to_docs' => $spToDocs,
                'doc_to_name' => $docToName,
                'ambiguous_docs' => $ambiguousDocs,
            ];
        };

        $map = SalesRules::cacheRemember('reservation_sp_map', 3600, $compute, allowStale: true, scope: 'invoices');
        if (! app()->runningUnitTests()) {
            self::$reservationMapMemo = $map;
        }

        return $map;
    }

    public static function salespersonCode(?object $user = null): ?string
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (! $u) {
            return null;
        }
        $code = trim((string) ($u->salesperson_code ?? ''));
        if ($code !== '' && $code !== '0') {
            return $code;
        }

        // Auto-resolve salesperson_code from bound reservation_doc_types if salesperson_code was not explicitly set
        $explicitDocs = self::parseDocTypes($u->reservation_doc_types ?? null);
        if ($explicitDocs !== []) {
            $map = self::discoverReservationSalespersonMap();
            foreach ($explicitDocs as $doc) {
                if (isset($map['doc_to_sp'][$doc])) {
                    return $map['doc_to_sp'][$doc];
                }
            }
        }

        return null;
    }

    /**
     * Automatically combines explicit reservation_doc_types with reservation doc_types
     * discovered from erp_sales_invoices for the user's salesperson_code.
     *
     * @return list<string>
     */
    public static function reservationDocTypes(?object $user = null): array
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (! $u) {
            return [];
        }

        $explicitDocs = self::parseDocTypes($u->reservation_doc_types ?? null);
        $spCode = trim((string) ($u->salesperson_code ?? ''));
        if ($explicitDocs === [] && ($spCode === '' || $spCode === '0')) {
            return [];
        }

        $docs = [];
        $map = self::discoverReservationSalespersonMap();
        foreach ($explicitDocs as $d) {
            if (! in_array($d, $map['ambiguous_docs'], true)) {
                $docs[$d] = $d;
            }
        }

        if ($spCode !== '' && $spCode !== '0') {
            foreach ($map['sp_to_docs'][$spCode] ?? [] as $autoDoc) {
                $docs[$autoDoc] = $autoDoc;
            }
        }

        return array_values($docs);
    }

    /**
     * Hash of a random secret nobody knows: auto-provisioned accounts cannot sign in
     * until an admin sets a temporary password, which the owner must then replace.
     */
    private static function unusablePasswordHash(): string
    {
        return Hash::make(Str::random(48));
    }

    /**
     * Automatically synchronize and bind staff_users with erp_salespersons and 207 reservation doc_types.
     *
     * @return array{created: int, updated: int, total_sales_staff: int}
     */
    public static function syncStaffFromErp(): array
    {
        $map = self::discoverReservationSalespersonMap();
        $spToDocs = $map['sp_to_docs'];
        $docToSp = $map['doc_to_sp'];

        $erpSalespersons = DB::table('erp_salespersons')
            ->where('is_active', true)
            ->where('salesperson_code', '!=', '0')
            ->where('salesperson_code', '!=', '')
            ->orderBy('salesperson_code')
            ->get();

        $staffRows = DB::table('staff_users')->orderBy('id')->get();
        $staffBySp = [];
        $staffByName = [];
        foreach ($staffRows as $s) {
            $sp = trim((string) ($s->salesperson_code ?? ''));
            if ($sp !== '') {
                $staffBySp[$sp] = $s;
            }
            $nm = mb_strtolower(trim((string) $s->name), 'UTF-8');
            if ($nm !== '') {
                $staffByName[$nm] = $s;
            }
        }

        $created = 0;
        $updated = 0;
        $now = now();

        // 0. Ensure the 5 executive read-only accounts exist (เสี่ย, เจ๊, ผู้จัดการทั่วไป, ผู้จัดการคลัง, ผู้จัดการสาขา)
        foreach (self::DEFAULT_EXECUTIVES as $exec) {
            $exists = DB::table('staff_users')->where('email', $exec['email'])->first();
            if (! $exists) {
                DB::table('staff_users')->insert([
                    'name' => $exec['name'],
                    'email' => $exec['email'],
                    'password' => self::unusablePasswordHash(),
                    'must_change_password' => true,
                    'role' => 'executive',
                    'salesperson_code' => null,
                    'reservation_doc_types' => null,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $created++;
            }
        }

        // 1. Auto-update any existing sales staff missing reservation_doc_types or salesperson_code
        $ambiguousDocs = $map['ambiguous_docs'] ?? [];
        foreach ($staffRows as $s) {
            if ($s->role !== 'sales') {
                continue;
            }
            $sp = trim((string) ($s->salesperson_code ?? ''));
            $docs = array_values(array_filter(
                self::parseDocTypes($s->reservation_doc_types ?? null),
                static fn (string $d): bool => ! in_array($d, $ambiguousDocs, true)
            ));

            if ($sp === '' && $docs !== []) {
                foreach ($docs as $d) {
                    if (isset($docToSp[$d])) {
                        $sp = $docToSp[$d];
                        break;
                    }
                }
            }

            if ($sp !== '' && isset($spToDocs[$sp])) {
                foreach ($spToDocs[$sp] as $autoDoc) {
                    if (! in_array($autoDoc, $docs, true)) {
                        $docs[] = $autoDoc;
                    }
                }
            }

            $normalizedDocs = self::normalizeReservationDocTypes($docs);
            $newSp = $sp !== '' ? $sp : null;

            if ($newSp !== $s->salesperson_code || $normalizedDocs !== $s->reservation_doc_types) {
                DB::table('staff_users')->where('id', $s->id)->update([
                    'salesperson_code' => $newSp,
                    'reservation_doc_types' => $normalizedDocs,
                    'updated_at' => $now,
                ]);
                if ($newSp !== null) {
                    $staffBySp[$newSp] = $s;
                }
                $updated++;
            }
        }

        // 2. Auto-provision staff_users accounts for every active ERP salesperson not yet in staff_users
        foreach ($erpSalespersons as $spRow) {
            $code = trim((string) $spRow->salesperson_code);
            $name = trim((string) $spRow->salesperson_name);
            $autoDocs = $spToDocs[$code] ?? [];
            $normalizedDocs = self::normalizeReservationDocTypes($autoDocs);

            if (isset($staffBySp[$code])) {
                continue;
            }

            // Check if an existing sales staff has the exact same Thai name
            $nameKey = mb_strtolower($name, 'UTF-8');
            if (isset($staffByName[$nameKey]) && $staffByName[$nameKey]->role === 'sales') {
                $existing = $staffByName[$nameKey];
                DB::table('staff_users')->where('id', $existing->id)->update([
                    'salesperson_code' => $code,
                    'reservation_doc_types' => $normalizedDocs ?? $existing->reservation_doc_types,
                    'updated_at' => $now,
                ]);
                $staffBySp[$code] = $existing;
                $updated++;

                continue;
            }

            $primaryDoc = $autoDocs[0] ?? null;
            $emailSlug = strtolower($primaryDoc ?: ('sp'.$code));
            $candidateEmail = "{$emailSlug}@popstar.local";
            if (DB::table('staff_users')->where('email', $candidateEmail)->exists()) {
                $candidateEmail = 'sp'.strtolower($code).'@popstar.local';
            }
            if (DB::table('staff_users')->where('email', $candidateEmail)->exists()) {
                continue;
            }

            $displayName = $primaryDoc ? "{$name} ({$primaryDoc})" : $name;
            DB::table('staff_users')->insert([
                'name' => $displayName,
                'email' => $candidateEmail,
                'password' => self::unusablePasswordHash(),
                'must_change_password' => true,
                'role' => 'sales',
                'salesperson_code' => $code,
                'reservation_doc_types' => $normalizedDocs,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created++;
        }

        $totalSalesStaff = DB::table('staff_users')->where('role', 'sales')->count();
        $totalExecutiveStaff = DB::table('staff_users')->where('role', 'executive')->count();

        return [
            'created' => $created,
            'updated' => $updated,
            'total_sales_staff' => $totalSalesStaff,
            'total_executive_staff' => $totalExecutiveStaff,
        ];
    }

    /**
     * @return list<string>
     */
    public static function parseDocTypes(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw)) {
            $parts = preg_split('/[\s,;]+/', $raw) ?: [];
        } else {
            return [];
        }

        $clean = [];
        foreach ($parts as $part) {
            $code = strtoupper(trim((string) $part));
            if ($code !== '' && preg_match('/^[A-Z0-9_-]{1,32}$/', $code)) {
                $clean[$code] = $code;
            }
        }

        return array_values($clean);
    }

    public static function normalizeReservationDocTypes(mixed $raw): ?string
    {
        $list = self::parseDocTypes($raw);

        return $list === [] ? null : implode(',', $list);
    }

    public const CLOSED_CUSTOMER_KEYWORDS = [
        'ยกเลิก',
        'ปิดกิจการ',
        'เลิกกิจการ',
        'ห้ามเปิดบิล',
        'ห้ามขาย',
        'ไม่ใช้งาน',
        'ไม่ใช้แล้ว',
        'เปลี่ยนใช้รหัส',
        'เปลี่ยนรหัสใหม่',
    ];

    /**
     * IDs of closed/disabled rows in erp_customers (AR_ENABLE <> 'Y' or closed Thai name markers).
     * Cached per ERP sync version (allowStale: false) so callers filter by fast integer NOT IN
     * instead of repeating 9 UTF-8 Thai NOT LIKE scans on every request.
     *
     * @return list<int>
     */
    private static function inactiveErpCustomerIds(): array
    {
        if (! app()->runningUnitTests() && self::$inactiveCustIdsMemo !== null) {
            return self::$inactiveCustIdsMemo;
        }

        $compute = static function (): array {
            return DB::table('erp_customers')
                ->where(static function (Builder $w): void {
                    $w->where(static function (Builder $en): void {
                        $en->whereNotNull('ar_enable')
                            ->whereRaw("TRIM(ar_enable) != ''")
                            ->whereRaw("UPPER(TRIM(ar_enable)) != 'Y'");
                    });
                    foreach (self::CLOSED_CUSTOMER_KEYWORDS as $kw) {
                        $w->orWhere('customer_name', 'like', '%'.$kw.'%');
                    }
                })
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        };

        $ids = SalesRules::cacheRemember('inactive_erp_customer_ids', 3600, $compute, allowStale: false, scope: 'customers');
        if (! app()->runningUnitTests()) {
            self::$inactiveCustIdsMemo = $ids;
        }

        return $ids;
    }

    /**
     * Exclude ERP customers that are closed/disabled in Bplus (AR_ENABLE <> 'Y' or cancelled/closed name markers).
     */
    public static function applyActiveCustomerFilter(Builder $query, string $alias = 'erp_customers', bool $allowNull = false): Builder
    {
        $inactiveIds = self::inactiveErpCustomerIds();
        if ($inactiveIds === []) {
            return $query;
        }

        $colId = "{$alias}.id";
        $applyNotIn = static function (Builder $w) use ($colId, $inactiveIds): void {
            foreach (array_chunk($inactiveIds, 500) as $chunk) {
                $w->whereNotIn($colId, $chunk);
            }
        };

        if ($allowNull) {
            return $query->where(static function (Builder $outer) use ($colId, $applyNotIn): void {
                $outer->whereNull($colId)
                    ->orWhere(static function (Builder $inner) use ($applyNotIn): void {
                        $applyNotIn($inner);
                    });
            });
        }

        return $query->where($applyNotIn);
    }

    public static function isClosedCustomerRecord(?string $arEnable, ?string $customerName): bool
    {
        if ($arEnable !== null && trim($arEnable) !== '' && strtoupper(trim($arEnable)) !== 'Y') {
            return true;
        }
        $name = (string) ($customerName ?? '');
        if ($name !== '') {
            foreach (self::CLOSED_CUSTOMER_KEYWORDS as $kw) {
                if (mb_stripos($name, $kw, 0, 'UTF-8') !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function query(string $alias = 'erp_customers', ?object $user = null): Builder
    {
        $query = DB::table('erp_customers as '.$alias);
        self::applyActiveCustomerFilter($query, $alias, false);

        return self::applyCustomerScope($query, $alias, $user);
    }

    /**
     * Restrict an erp_customers query to customers owned by the salesperson's Bplus salesperson_code
     * (AR_SLMNCODE), plus unassigned ('0'/blank) debtors to whom the salesperson has actual posted sales.
     */
    public static function applyCustomerScope(Builder $query, string $alias = 'erp_customers', ?object $user = null): Builder
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (self::isManager($u)) {
            return $query;
        }

        $spCode = self::salespersonCode($u);

        if ($spCode === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($w) use ($alias, $spCode): void {
            self::addErpCustomerOwnershipClauses($w, $alias, $spCode);
        });
    }

    /**
     * Scope a joined query that has both an erp_customers alias and a crm_leads alias.
     */
    public static function applyCustomerAndLeadScope(
        Builder $query,
        string $erpAlias,
        string $leadAlias,
        ?object $user = null
    ): Builder {
        $u = $user ?? Auth::guard('staff')->user();
        if (self::isManager($u)) {
            return $query;
        }

        if (! $u) {
            return $query->whereRaw('1 = 0');
        }

        $spCode = self::salespersonCode($u);
        $userId = (int) $u->id;

        return $query->where(function ($w) use ($erpAlias, $leadAlias, $spCode, $userId): void {
            $w->where("{$leadAlias}.owner_staff_id", $userId);
            if ($spCode !== null) {
                $w->orWhere("{$leadAlias}.assigned_salesperson_code", $spCode);
                $w->orWhere(function ($erpW) use ($erpAlias, $spCode): void {
                    $erpW->whereNotNull("{$erpAlias}.id")
                        ->where(function ($inner) use ($erpAlias, $spCode): void {
                            self::addErpCustomerOwnershipClauses($inner, $erpAlias, $spCode);
                        });
                });
            }
        });
    }

    public static function canAccessCustomerAndLead(?object $erp, ?object $lead, ?object $user = null): bool
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (self::isManager($u)) {
            return true;
        }
        if (! $u) {
            return false;
        }

        $spCode = self::salespersonCode($u);
        if ($lead && ((int) $lead->owner_staff_id === (int) $u->id || ($spCode !== null && $lead->assigned_salesperson_code === $spCode))) {
            return true;
        }

        if ($erp && isset($erp->id)) {
            return self::query('c', $u)->where('c.id', (int) $erp->id)->exists();
        }

        return false;
    }

    /**
     * Restrict an erp_sales_invoices query so salespersons only see bills credited directly
     * to their Bplus salesperson_code (SLDETAIL on sales/returns, AROE_SLMN on reservations),
     * matching Bplus salesperson commission reports 100%.
     */
    public static function applyInvoiceScope(
        Builder $query,
        string $invAlias = 'erp_sales_invoices',
        ?object $user = null
    ): Builder {
        $u = $user ?? Auth::guard('staff')->user();
        if (self::isManager($u)) {
            return $query;
        }

        $spCode = self::salespersonCode($u);

        if ($spCode === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where("{$invAlias}.salesperson_code", $spCode);
    }

    /**
     * Unassigned ('0'/blank AR_SLMNCODE) erp_customers.id values to whom this salesperson
     * has actual posted sales. Cached per salesperson_code (allowStale: false) so customer
     * list queries avoid running a correlated EXISTS across ~433k invoice rows on every page load.
     *
     * @return list<int>
     */
    private static function unassignedCustomerIdsForSalesperson(string $spCode): array
    {
        if (! app()->runningUnitTests() && array_key_exists($spCode, self::$unassignedCustIdsMemo)) {
            return self::$unassignedCustIdsMemo[$spCode];
        }

        $compute = static function () use ($spCode): array {
            $sub = DB::table('erp_sales_invoices as s_inv')
                ->where('s_inv.salesperson_code', $spCode)
                ->select('s_inv.source_system', 's_inv.erp_customer_code')
                ->distinct();
            SalesRules::applyActualSalesScope($sub, 's_inv');

            return DB::table('erp_customers as u_c')
                ->joinSub($sub, 's_inv', static function ($join): void {
                    $join->on('s_inv.source_system', '=', 'u_c.source_system')
                        ->on('s_inv.erp_customer_code', '=', 'u_c.erp_customer_code');
                })
                ->where(static function (Builder $spBlank): void {
                    $spBlank->whereNull('u_c.salesperson_code')
                        ->orWhereRaw("TRIM(u_c.salesperson_code) IN ('', '0')");
                })
                ->pluck('u_c.id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        };

        $ids = SalesRules::cacheRemember('sp_unassigned_cust_ids:'.$spCode, 3600, $compute, allowStale: false, scope: 'sales_cust');
        if (! app()->runningUnitTests()) {
            self::$unassignedCustIdsMemo[$spCode] = $ids;
        }

        return $ids;
    }

    /** Days of reservations that put a shop on a route. */
    public const ROUTE_LOOKBACK_DAYS = 90;

    /**
     * Routes an admin confirmed for this user (staff_users.reservation_doc_types), without auto-discovered ones.
     *
     * @return list<string>
     */
    public static function confirmedRoutes(?object $user = null): array
    {
        $u = $user ?? Auth::guard('staff')->user();

        return $u ? self::parseDocTypes($u->reservation_doc_types ?? null) : [];
    }

    /**
     * erp_customers ids that had a non-cancelled reservation on any of the given routes in the last 90 days.
     *
     * @param  list<string>  $routes
     * @return list<int>
     */
    public static function routeCustomerIds(array $routes): array
    {
        if ($routes === []) {
            return [];
        }
        sort($routes);

        $compute = static fn (): array => DB::table('erp_sales_invoices as r')
            ->join('erp_customers as c', static function ($j): void {
                $j->on('c.source_system', '=', 'r.source_system')->on('c.erp_customer_code', '=', 'r.erp_customer_code');
            })
            ->where('r.dt_properties', 207)
            ->where('r.status', '!=', 'cancelled')
            ->where('r.sold_at', '>=', now()->subDays(self::ROUTE_LOOKBACK_DAYS))
            ->whereIn(DB::raw('UPPER(r.doc_type)'), $routes)
            ->distinct()
            ->pluck('c.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if (app()->runningUnitTests()) {
            return $compute();
        }

        return SalesRules::cacheRemember('route_customer_ids:'.implode(',', $routes), 900, $compute, allowStale: true, scope: 'sales_cust');
    }

    /**
     * Bplus sales routes (erp_customers.route_code) an admin confirmed for this user. Route '0' (ไม่กำหนด) never counts.
     *
     * @return list<string>
     */
    public static function confirmedSalesRoutes(?object $user = null): array
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (! $u) {
            return [];
        }

        return array_values(array_filter(
            self::parseDocTypes($u->sales_route_codes ?? null),
            static fn (string $code): bool => $code !== '0'
        ));
    }

    /**
     * Field-work scope: the user's own customers, every shop on their confirmed reservation routes (Bxx),
     * and every shop whose Bplus sales route is confirmed for them.
     * Used for plans, visits and map pins only; bills and sales figures stay on applyCustomerScope.
     */
    public static function applyFieldScope(Builder $query, string $alias = 'erp_customers', ?object $user = null): Builder
    {
        $u = $user ?? Auth::guard('staff')->user();
        if (self::isManager($u)) {
            return $query;
        }

        $spCode = self::salespersonCode($u);
        $routeIds = self::routeCustomerIds(self::confirmedRoutes($u));
        $salesRoutes = self::confirmedSalesRoutes($u);
        if ($spCode === null && $routeIds === [] && $salesRoutes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $w) use ($alias, $spCode, $routeIds, $salesRoutes): void {
            if ($spCode !== null) {
                $w->orWhere(function (Builder $own) use ($alias, $spCode): void {
                    self::addErpCustomerOwnershipClauses($own, $alias, $spCode);
                });
            }
            foreach (array_chunk($routeIds, 500) as $chunk) {
                $w->orWhereIn("{$alias}.id", $chunk);
            }
            if ($salesRoutes !== []) {
                $w->orWhereIn("{$alias}.route_code", $salesRoutes);
            }
        });
    }

    private static function addErpCustomerOwnershipClauses(
        Builder $w,
        string $alias,
        string $spCode
    ): void {
        $extraIds = self::unassignedCustomerIdsForSalesperson($spCode);
        $w->where("{$alias}.salesperson_code", $spCode);
        foreach (array_chunk($extraIds, 500) as $chunk) {
            $w->orWhereIn("{$alias}.id", $chunk);
        }
    }
}
