<?php

namespace App\Modules\CRM;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bplus links customers to salespeople but never links salespeople to delivery routes (reservation books Bxx).
 * Every reservation still carries the salesperson who keyed it, so this controller reads the last 90 days of
 * reservations, suggests the main salesperson of each route, and lets an admin confirm the link on the staff user
 * (staff_users.reservation_doc_types). The CRM owns the confirmed link; Bplus is never written to.
 */
final class RouteAssignmentController extends Controller
{
    private const LOOKBACK_DAYS = 90;

    /** Share of a route's reservations one salesperson needs before the route counts as theirs. */
    private const CLEAR_OWNER_SHARE = 0.80;

    public function index(): JsonResponse
    {
        abort_unless(CustomerAccess::isManager(Auth::guard('staff')->user()), 403);

        $since = now()->subDays(self::LOOKBACK_DAYS);
        $rows = DB::table('erp_sales_invoices')
            ->where('dt_properties', 207)
            ->where('status', '!=', 'cancelled')
            ->where('sold_at', '>=', $since)
            ->whereNotNull('doc_type')
            ->where('doc_type', '!=', '')
            ->groupBy('doc_type', 'salesperson_code')
            ->selectRaw('doc_type, salesperson_code, MAX(salesperson_name) as salesperson_name, COUNT(*) as doc_count, COUNT(DISTINCT erp_customer_code) as customer_count, MAX(sold_at) as last_at')
            ->get();

        $routeCustomers = DB::table('erp_sales_invoices')
            ->where('dt_properties', 207)
            ->where('status', '!=', 'cancelled')
            ->where('sold_at', '>=', $since)
            ->whereNotNull('doc_type')
            ->groupBy('doc_type')
            ->selectRaw('doc_type, COUNT(DISTINCT erp_customer_code) as customer_count')
            ->pluck('customer_count', 'doc_type');

        $staff = DB::table('staff_users')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'salesperson_code', 'reservation_doc_types', ...(Schema::hasColumn('staff_users', 'sales_route_codes') ? ['sales_route_codes'] : [])]);

        $staffBySp = [];
        $assigned = [];
        $assignedSales = [];
        foreach ($staff as $s) {
            $sp = trim((string) ($s->salesperson_code ?? ''));
            if ($sp !== '' && $sp !== '0') {
                $staffBySp[$sp][] = ['id' => (int) $s->id, 'name' => $s->name];
            }
            foreach (CustomerAccess::parseDocTypes($s->reservation_doc_types) as $doc) {
                $assigned[$doc][] = ['id' => (int) $s->id, 'name' => $s->name];
            }
            foreach (CustomerAccess::confirmedSalesRoutes($s) as $code) {
                $assignedSales[$code][] = ['id' => (int) $s->id, 'name' => $s->name];
            }
        }

        $byRoute = [];
        foreach ($rows as $r) {
            $byRoute[strtoupper(trim((string) $r->doc_type))][] = $r;
        }

        $routes = [];
        foreach ($byRoute as $doc => $list) {
            $total = array_sum(array_map(static fn ($r): int => (int) $r->doc_count, $list));
            usort($list, static fn ($a, $b): int => (int) $b->doc_count <=> (int) $a->doc_count);

            $salespeople = [];
            foreach ($list as $r) {
                $sp = trim((string) $r->salesperson_code);
                $known = $sp !== '' && $sp !== '0';
                $salespeople[] = [
                    'code' => $known ? $sp : null,
                    'name' => $known ? trim((string) $r->salesperson_name) : 'ไม่ระบุเซลล์',
                    'doc_count' => (int) $r->doc_count,
                    'customer_count' => (int) $r->customer_count,
                    'share' => $total > 0 ? round((int) $r->doc_count / $total, 3) : 0,
                    'staff' => $known ? ($staffBySp[$sp] ?? []) : [],
                ];
            }

            $routes[] = [
                'doc_type' => $doc,
                'kind' => 'reservation',
                'label' => "สายรถ {$doc}",
                'doc_count' => $total,
                'customer_count' => (int) ($routeCustomers[$doc] ?? 0),
                'last_at' => max(array_map(static fn ($r) => (string) $r->last_at, $list)),
                ...$this->judge($salespeople, 'doc_count', $assigned[$doc] ?? []),
            ];
        }
        usort($routes, static fn (array $a, array $b): int => strnatcmp($a['doc_type'], $b['doc_type']));

        return response()->json([
            'lookback_days' => self::LOOKBACK_DAYS,
            'clear_owner_share' => self::CLEAR_OWNER_SHARE,
            'routes' => $routes,
            'sales_routes' => $this->salesRoutes($staffBySp, $assignedSales),
            'staff' => $staff->map(static fn ($s): array => [
                'id' => (int) $s->id,
                'name' => $s->name,
                'salesperson_code' => $s->salesperson_code,
                'routes' => CustomerAccess::parseDocTypes($s->reservation_doc_types),
                'sales_routes' => CustomerAccess::confirmedSalesRoutes($s),
            ])->values(),
        ]);
    }

    /**
     * Bplus sales routes (ARFILE route code): who owns the active customers on each route.
     *
     * @param  array<string, list<array{id: int, name: string}>>  $staffBySp
     * @param  array<string, list<array{id: int, name: string}>>  $assigned
     * @return list<array<string, mixed>>
     */
    private function salesRoutes(array $staffBySp, array $assigned): array
    {
        $q = DB::table('erp_customers as c')
            ->leftJoin('erp_salespersons as s', 's.salesperson_code', '=', 'c.salesperson_code')
            ->whereNotNull('c.route_code')
            ->whereNotIn('c.route_code', ['', '0']);
        CustomerAccess::applyActiveCustomerFilter($q, 'c', false);
        $rows = $q->groupBy('c.route_code', 'c.salesperson_code')
            ->selectRaw('c.route_code, c.salesperson_code, MAX(c.route_name) as route_name, MAX(s.salesperson_name) as salesperson_name, COUNT(*) as customer_count')
            ->get();

        $byRoute = [];
        foreach ($rows as $r) {
            $byRoute[trim((string) $r->route_code)][] = $r;
        }

        $out = [];
        foreach ($byRoute as $code => $list) {
            $total = array_sum(array_map(static fn ($r): int => (int) $r->customer_count, $list));
            usort($list, static fn ($a, $b): int => (int) $b->customer_count <=> (int) $a->customer_count);
            $salespeople = array_map(static function ($r) use ($total, $staffBySp): array {
                $sp = trim((string) $r->salesperson_code);
                $known = $sp !== '' && $sp !== '0';

                return [
                    'code' => $known ? $sp : null,
                    'name' => $known ? trim((string) ($r->salesperson_name ?: ($staffBySp[$sp][0]['name'] ?? "เซลล์ {$sp}"))) : 'ไม่ระบุเซลล์',
                    'customer_count' => (int) $r->customer_count,
                    'share' => $total > 0 ? round((int) $r->customer_count / $total, 3) : 0,
                    'staff' => $known ? ($staffBySp[$sp] ?? []) : [],
                ];
            }, $list);

            $out[] = [
                'doc_type' => "S:{$code}",
                'kind' => 'sales',
                'route_code' => $code,
                'label' => trim((string) $list[0]->route_name) ?: "สาย {$code}",
                'customer_count' => $total,
                ...$this->judge($salespeople, 'customer_count', $assigned[$code] ?? []),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strnatcmp($a['route_code'], $b['route_code']));

        return $out;
    }

    /**
     * Picks the suggested staff user and status for one route from its salesperson breakdown.
     *
     * @param  list<array<string, mixed>>  $salespeople  sorted by $weight, descending
     * @param  list<array{id: int, name: string}>  $assignedStaff
     * @return array<string, mixed>
     */
    private function judge(array $salespeople, string $weight, array $assignedStaff): array
    {
        $top = collect($salespeople)->first(static fn (array $p): bool => $p['code'] !== null);
        $knownTotal = array_sum(array_map(static fn (array $p): int => $p['code'] !== null ? $p[$weight] : 0, $salespeople));
        $topShare = $top && $knownTotal > 0 ? $top[$weight] / $knownTotal : 0;
        $suggested = $top && $topShare >= self::CLEAR_OWNER_SHARE ? ($top['staff'][0] ?? null) : null;

        $status = match (true) {
            $top === null => 'no_salesperson',
            $topShare < self::CLEAR_OWNER_SHARE => $assignedStaff === [] ? 'shared' : 'confirmed',
            $assignedStaff === [] => 'suggested',
            in_array($suggested['id'] ?? null, array_column($assignedStaff, 'id'), true) => 'confirmed',
            default => 'mismatch',
        };

        return [
            'top_salesperson' => $top,
            'top_share' => round($topShare, 3),
            'salespeople' => array_slice($salespeople, 0, 6),
            'assigned_staff' => $assignedStaff,
            'suggested_staff' => $suggested,
            'status' => $status,
        ];
    }

    /**
     * Sets which staff users run a reservation route. Replaces the route's current assignees with the given list.
     */
    public function assign(Request $request, string $docType): JsonResponse
    {
        return $this->assignTo($request, 'reservation_doc_types', strtoupper(trim($docType)));
    }

    /**
     * Sets which staff users work a Bplus sales route (ARFILE route code).
     */
    public function assignSales(Request $request, string $routeCode): JsonResponse
    {
        $code = trim($routeCode);
        abort_if($code === '0', 422, 'สาย "ไม่กำหนด" ผูกกับเซลล์ไม่ได้');
        abort_unless(Schema::hasColumn('staff_users', 'sales_route_codes'), 503, 'ยังไม่ได้อัปเดตฐานข้อมูลสำหรับสายการขาย');

        return $this->assignTo($request, 'sales_route_codes', $code);
    }

    private function assignTo(Request $request, string $column, string $code): JsonResponse
    {
        $actor = Auth::guard('staff')->user();
        abort_unless(CustomerAccess::isAdmin($actor) || $actor?->role === 'manager', 403);
        abort_unless(preg_match('/^[A-Z0-9]{1,10}$/', $code) === 1, 422, 'รหัสสายไม่ถูกต้อง');
        $data = $request->validate([
            'staff_ids' => ['present', 'array', 'max:10'],
            'staff_ids.*' => ['integer', 'exists:staff_users,id'],
        ]);
        $wanted = array_map('intval', $data['staff_ids']);

        DB::transaction(function () use ($column, $code, $wanted, $actor): void {
            $users = DB::table('staff_users')->lockForUpdate()->get(['id', $column]);
            foreach ($users as $u) {
                $codes = CustomerAccess::parseDocTypes($u->{$column});
                $has = in_array($code, $codes, true);
                $should = in_array((int) $u->id, $wanted, true);
                if ($has === $should) {
                    continue;
                }
                $codes = $should ? [...$codes, $code] : array_values(array_diff($codes, [$code]));
                $value = CustomerAccess::normalizeReservationDocTypes($codes);
                DB::table('staff_users')->where('id', $u->id)->update([$column => $value, 'updated_at' => now()]);
                DB::table('crm_audit_logs')->insert([
                    'entity_type' => 'staff_user',
                    'entity_id' => $u->id,
                    'action' => $should ? 'route_assigned' : 'route_unassigned',
                    'changes' => json_encode(['route' => $code, $column => $value], JSON_UNESCAPED_UNICODE),
                    'actor_staff_id' => $actor->id,
                    'created_at' => now(),
                ]);
            }
        });
        CustomerAccess::clearCache();

        return $this->index();
    }
}
