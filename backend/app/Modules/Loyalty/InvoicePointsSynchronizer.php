<?php

namespace App\Modules\Loyalty;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Idempotently reconciles loyalty points against the current ERP invoice state.
 * It appends an adjustment row instead of rewriting an existing ledger entry.
 *
 * Points are capped per shop per calendar month (by sale date, Thai time). Within a month,
 * invoices earn in sale order until the cap is reached, so the result does not depend on
 * the order in which invoices were synced. The cap comes from the shop's tier at the start
 * of that month, falling back to the rule's cap.
 */
final class InvoicePointsSynchronizer
{
    private const INVOICE_COLUMNS = ['source_system', 'branch_code', 'doc_type', 'invoice_no', 'erp_customer_code', 'sold_at', 'before_vat_amount', 'net_amount', 'doc_category', 'status'];

    public static function syncByBusinessKey(string $source, array $key, mixed $now): void
    {
        $invoice = DB::table('erp_sales_invoices')->where([
            'source_system' => $source,
            'branch_code' => $key['branch_code'],
            'doc_type' => $key['doc_type'],
            'invoice_no' => $key['invoice_no'],
        ])->first(self::INVOICE_COLUMNS);
        if (! $invoice) {
            return;
        }

        $context = self::context((string) $invoice->source_system, (string) $invoice->erp_customer_code);
        if ($context === null) {
            return;
        }

        $query = DB::table('erp_sales_invoices')
            ->where('source_system', $invoice->source_system)
            ->where('erp_customer_code', $invoice->erp_customer_code);
        if ($invoice->sold_at === null) {
            $query->whereNull('sold_at');
        } else {
            $monthStart = self::monthStart($invoice->sold_at);
            $query->where('sold_at', '>=', $monthStart)->where('sold_at', '<', $monthStart->copy()->addMonth());
        }

        self::reconcile($context, $query->get(self::INVOICE_COLUMNS), $now);
    }

    public static function syncCustomer(string $source, string $erpCustomerCode, mixed $now): void
    {
        $context = self::context($source, $erpCustomerCode);
        if ($context === null) {
            return;
        }

        $invoices = DB::table('erp_sales_invoices')
            ->where('source_system', $source)
            ->where('erp_customer_code', $erpCustomerCode)
            ->get(self::INVOICE_COLUMNS);

        self::reconcile($context, $invoices, $now);
    }

    /**
     * @return array{member_id: int, rule: object, source: string, customer_code: string}|null
     */
    private static function context(string $source, string $erpCustomerCode): ?array
    {
        $memberId = DB::table('member_erp_links as l')
            ->join('erp_customers as c', 'c.id', '=', 'l.erp_customer_id')
            ->where('c.source_system', $source)
            ->where('c.erp_customer_code', $erpCustomerCode)
            ->where('l.verification_status', 'verified')
            ->whereNotNull('l.verified_at')
            ->value('l.member_account_id');
        $rule = DB::table('loyalty_rules')->where('is_active', true)->orderByDesc('id')->first();
        if (! $memberId || ! $rule) {
            return null;
        }

        return ['member_id' => (int) $memberId, 'rule' => $rule, 'source' => $source, 'customer_code' => $erpCustomerCode];
    }

    /**
     * @param  array{member_id: int, rule: object, source: string, customer_code: string}  $context
     * @param  Collection<int, object>  $invoices
     */
    private static function reconcile(array $context, Collection $invoices, mixed $now): void
    {
        if ($invoices->isEmpty()) {
            return;
        }
        $rule = $context['rule'];

        $targets = [];
        $months = $invoices->groupBy(fn (object $i): string => $i->sold_at === null ? 'none' : self::monthStart($i->sold_at)->format('Y-m'));
        foreach ($months as $monthKey => $monthInvoices) {
            $cap = $monthKey === 'none' ? null : self::monthlyCap($context, self::monthStart($monthInvoices->first()->sold_at));
            $running = 0;
            $ordered = $monthInvoices->sortBy(fn (object $i): string => ((string) $i->sold_at).'|'.$i->branch_code.'|'.$i->doc_type.'|'.$i->invoice_no);
            foreach ($ordered as $invoice) {
                $raw = LoyaltyController::calculatePointsForAmount(
                    (float) ($invoice->before_vat_amount ?? $invoice->net_amount),
                    $rule,
                    (string) $invoice->doc_category,
                    (string) $invoice->status
                );
                if ($cap !== null) {
                    // Earn up to the cap; a credit note can only take back points the month actually paid out.
                    $raw = $raw >= 0 ? min($raw, max(0, $cap - $running)) : max($raw, -$running);
                }
                $running += $raw;
                $targets[self::referenceId($invoice)] = $raw;
            }
        }

        $existing = DB::table('loyalty_points_ledger')
            ->where('member_account_id', $context['member_id'])
            ->where('entry_type', 'erp_invoice')
            ->where('reference_type', 'erp_sales_invoice')
            ->whereIn('reference_id', array_keys($targets))
            ->groupBy('reference_id')
            ->select('reference_id', DB::raw('SUM(points_delta) as credited'), DB::raw('MAX(id) as last_id'))
            ->get()
            ->keyBy('reference_id');

        $batch = [];
        foreach ($targets as $referenceId => $target) {
            $prev = $existing->get($referenceId);
            $credited = $prev ? (int) $prev->credited : 0;
            $delta = $target - $credited;
            if ($delta === 0) {
                continue;
            }
            $lastEntryId = $prev ? (int) $prev->last_id : 0;
            $batch[] = [
                'member_account_id' => $context['member_id'],
                'event_key' => 'ERP-INVOICE:'.$referenceId.':'.hash('sha256', $lastEntryId.'|'.$credited.'|'.$target.'|'.$rule->id),
                'points_delta' => $delta,
                'reason' => 'ERP invoice points reconciliation',
                'entry_type' => 'erp_invoice',
                'reference_type' => 'erp_sales_invoice',
                'reference_id' => $referenceId,
                'rule_id' => $rule->id,
                'created_at' => $now,
            ];
        }

        foreach (array_chunk($batch, 250) as $chunk) {
            DB::table('loyalty_points_ledger')->insertOrIgnore($chunk);
        }
    }

    /**
     * @param  array{member_id: int, rule: object, source: string, customer_code: string}  $context
     */
    private static function monthlyCap(array $context, Carbon $monthStart): ?int
    {
        $tier = MemberTier::activeTiers()->isEmpty()
            ? null
            : MemberTier::forCustomerAt($context['source'], $context['customer_code'], $monthStart)['tier'];
        $cap = $tier->monthly_point_cap ?? ($context['rule']->monthly_point_cap ?? null);

        return $cap === null ? null : (int) $cap;
    }

    private static function monthStart(mixed $soldAt): Carbon
    {
        return Carbon::parse($soldAt, config('app.timezone'))->timezone(config('app.timezone'))->startOfMonth();
    }

    private static function referenceId(object $invoice): string
    {
        return hash('sha256', implode('|', [$invoice->source_system, $invoice->branch_code, $invoice->doc_type, $invoice->invoice_no]));
    }
}
