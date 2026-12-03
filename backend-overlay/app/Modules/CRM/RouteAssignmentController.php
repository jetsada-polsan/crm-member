<?php

namespace App\Modules\CRM;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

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
            ->get(['id', 'name', 'role', 'salesperson_code', 'reservation_doc_types']);

        $staffBySp = [];
        $assigned = [];
        foreach ($staff as $s) {
            $sp = trim((string) ($s->salesperson_code ?? ''));
            if ($sp !== '' && $sp !== '0') {
                $staffBySp[$sp][] = ['id' => (int) $s->id, 'name' => $s->name];
            }
            foreach (CustomerAccess::parseDocTypes($s->reservation_doc_types) as $doc) {
                $assigned[$doc][] = ['id' => (int) $s->id, 'name' => $s->name];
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

            $top = collect($salespeople)->first(static fn (array $p): bool => $p['code'] !== null);
            $knownTotal = array_sum(array_map(static fn (array $p): int => $p['code'] !== null ? $p['doc_count'] : 0, $salespeople));
            $topShare = $top && $knownTotal > 0 ? $top['doc_count'] / $knownTotal : 0;
            $assignedStaff = $assigned[$doc] ?? [];
            $suggested = $top && $topShare >= self::CLEAR_OWNER_SHARE ? ($top['staff'][0] ?? null) : null;

            $status = match (true) {
                $top === null => 'no_salesperson',
                $topShare < self::CLEAR_OWNER_SHARE => 'shared',
                $assignedStaff === [] => 'suggested',
                in_array($suggested['id'] ?? null, array_column($assignedStaff, 'id'), true) => 'confirmed',
                default => 'mismatch',
            };

            $routes[] = [
                'doc_type' => $doc,
                'doc_count' => $total,
                'customer_count' => (int) ($routeCustomers[$doc] ?? 0),
                'last_at' => max(array_map(static fn ($r) => (string) $r->last_at, $list)),
                'top_salesperson' => $top,
                'top_share' => round($topShare, 3),
                'salespeople' => array_slice($salespeople, 0, 6),
                'assigned_staff' => $assignedStaff,
                'suggested_staff' => $suggested,
                'status' => $status,
            ];
        }
        usort($routes, static fn (array $a, array $b): int => strnatcmp($a['doc_type'], $b['doc_type']));

        return response()->json([
            'lookback_days' => self::LOOKBACK_DAYS,
            'clear_owner_share' => self::CLEAR_OWNER_SHARE,
            'routes' => $routes,
            'staff' => $staff->map(static fn ($s): array => [
                'id' => (int) $s->id,
                'name' => $s->name,
                'salesperson_code' => $s->salesperson_code,
                'routes' => CustomerAccess::parseDocTypes($s->reservation_doc_types),
            ])->values(),
        ]);
    }

    /**
     * Sets which staff users run a route. Replaces the route's current assignees with the given list.
     */
    public function assign(Request $request, string $docType): JsonResponse
    {
        $actor = Auth::guard('staff')->user();
        abort_unless(CustomerAccess::isAdmin($actor) || $actor?->role === 'manager', 403);

        $doc = strtoupper(trim($docType));
        abort_unless(preg_match('/^[A-Z0-9]{1,10}$/', $doc) === 1, 422, 'รหัสสายไม่ถูกต้อง');
        $data = $request->validate([
            'staff_ids' => ['present', 'array', 'max:10'],
            'staff_ids.*' => ['integer', 'exists:staff_users,id'],
        ]);
        $wanted = array_map('intval', $data['staff_ids']);

        DB::transaction(function () use ($doc, $wanted, $actor): void {
            $users = DB::table('staff_users')->lockForUpdate()->get(['id', 'reservation_doc_types']);
            foreach ($users as $u) {
                $docs = CustomerAccess::parseDocTypes($u->reservation_doc_types);
                $has = in_array($doc, $docs, true);
                $should = in_array((int) $u->id, $wanted, true);
                if ($has === $should) {
                    continue;
                }
                $docs = $should ? [...$docs, $doc] : array_values(array_diff($docs, [$doc]));
                $value = CustomerAccess::normalizeReservationDocTypes($docs);
                DB::table('staff_users')->where('id', $u->id)->update(['reservation_doc_types' => $value, 'updated_at' => now()]);
                DB::table('crm_audit_logs')->insert([
                    'entity_type' => 'staff_user',
                    'entity_id' => $u->id,
                    'action' => $should ? 'route_assigned' : 'route_unassigned',
                    'changes' => json_encode(['route' => $doc, 'reservation_doc_types' => $value], JSON_UNESCAPED_UNICODE),
                    'actor_staff_id' => $actor->id,
                    'created_at' => now(),
                ]);
            }
        });
        CustomerAccess::clearCache();

        return $this->index();
    }
}
