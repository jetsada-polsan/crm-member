<?php

namespace App\Modules\Loyalty;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Works out a shop's tier from its net before-VAT spend in the 90 days before a given moment.
 */
final class MemberTier
{
    public const WINDOW_DAYS = 90;

    /**
     * @return array{spend: float, tier: ?object, next: ?object}
     */
    public static function forCustomerAt(string $source, string $erpCustomerCode, Carbon $at): array
    {
        $spend = self::spendBefore($source, $erpCustomerCode, $at);
        $tiers = self::activeTiers();
        $tier = null;
        $next = null;
        foreach ($tiers as $candidate) {
            if ($spend >= (float) $candidate->min_spend_3m) {
                $tier = $candidate;
            } elseif ($next === null) {
                $next = $candidate;
            }
        }

        return ['spend' => $spend, 'tier' => $tier, 'next' => $next];
    }

    /**
     * @return array{spend: float, tier: ?object, next: ?object}|null null when the member has no verified ERP shop
     */
    public static function forMember(int $memberId, ?Carbon $at = null): ?array
    {
        $customer = DB::table('member_erp_links as l')
            ->join('erp_customers as c', 'c.id', '=', 'l.erp_customer_id')
            ->where('l.member_account_id', $memberId)
            ->where('l.verification_status', 'verified')
            ->whereNotNull('l.verified_at')
            ->first(['c.source_system', 'c.erp_customer_code']);

        return $customer ? self::forCustomerAt((string) $customer->source_system, (string) $customer->erp_customer_code, $at ?? now()) : null;
    }

    /**
     * True when a shop at $tier may take a reward that requires $requiredCode (null = open to everyone).
     */
    public static function meets(?object $tier, ?string $requiredCode): bool
    {
        if ($requiredCode === null || $requiredCode === '') {
            return true;
        }
        $required = self::activeTiers()->firstWhere('code', $requiredCode);
        if ($required === null) {
            return true;
        }

        return $tier !== null && (int) $tier->sort_order >= (int) $required->sort_order;
    }

    /**
     * @return Collection<int, object>
     */
    public static function activeTiers(): Collection
    {
        if (! Schema::hasTable('loyalty_tiers')) {
            return collect();
        }

        return DB::table('loyalty_tiers')->where('is_active', true)->orderBy('sort_order')->orderBy('min_spend_3m')->get();
    }

    public static function tierName(?string $code): ?string
    {
        return $code ? (self::activeTiers()->firstWhere('code', $code)->name ?? $code) : null;
    }

    private static function spendBefore(string $source, string $erpCustomerCode, Carbon $at): float
    {
        $rows = DB::table('erp_sales_invoices')
            ->where('source_system', $source)
            ->where('erp_customer_code', $erpCustomerCode)
            ->where('sold_at', '>=', $at->copy()->subDays(self::WINDOW_DAYS))
            ->where('sold_at', '<', $at)
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('doc_category', 'sale')->where('status', 'posted'))
                ->orWhere(fn ($r) => $r->where('doc_category', 'return')->whereIn('status', ['posted', 'returned'])))
            ->selectRaw('doc_category, COALESCE(SUM(ABS(COALESCE(before_vat_amount, net_amount))), 0) as total')
            ->groupBy('doc_category')
            ->pluck('total', 'doc_category');

        return max(0.0, (float) ($rows['sale'] ?? 0) - (float) ($rows['return'] ?? 0));
    }
}
