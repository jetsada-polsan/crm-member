<?php

namespace App\Modules\Loyalty;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spends a verified member's points on a reward: deducts the ledger, reduces stock and opens a pending redemption.
 */
final class RewardRedemption
{
    /**
     * @return array{ok: true, status: int, redemption_id: int, voucher_code: string, points_spent: int, remaining_balance: int, reward_title: string}|array{ok: false, status: int, error: string}
     */
    public function redeem(int $memberId, int $rewardId): array
    {
        $verified = DB::table('member_erp_links')
            ->where('member_account_id', $memberId)
            ->where('verification_status', 'verified')
            ->whereNotNull('verified_at')
            ->whereNotNull('erp_customer_id')
            ->exists();
        if (! $verified) {
            return ['ok' => false, 'status' => 403, 'error' => 'Member ERP verification required before redeeming rewards'];
        }

        return DB::transaction(function () use ($memberId, $rewardId): array {
            $now = now();
            // Serialize all balance-changing redemptions for this member, including
            // concurrent requests for different rewards.
            $member = DB::table('member_accounts')->where('id', $memberId)->lockForUpdate()->first();
            if (! $member || $member->status !== 'active') {
                return ['ok' => false, 'status' => 403, 'error' => 'Active member account required'];
            }

            $reward = DB::table('loyalty_rewards')->where('id', $rewardId)->lockForUpdate()->first();
            if (! $reward || ! $reward->is_active) {
                return ['ok' => false, 'status' => 404, 'error' => 'Reward not available'];
            }
            if (($reward->valid_from && $reward->valid_from > $now) || ($reward->valid_until && $reward->valid_until < $now)) {
                return ['ok' => false, 'status' => 422, 'error' => 'Reward outside validity period'];
            }
            if ($reward->stock_qty !== null && (int) $reward->stock_qty <= 0) {
                return ['ok' => false, 'status' => 409, 'error' => 'Reward out of stock'];
            }
            $requiredTier = $reward->min_tier_code ?? null;
            if ($requiredTier && ! MemberTier::meets(MemberTier::forMember($memberId)['tier'] ?? null, $requiredTier)) {
                return ['ok' => false, 'status' => 403, 'error' => 'ของรางวัลนี้สำหรับสมาชิกระดับ '.MemberTier::tierName($requiredTier).' ขึ้นไป'];
            }

            $balance = (int) DB::table('loyalty_points_ledger')
                ->where('member_account_id', $memberId)
                ->sum('points_delta');
            $cost = (int) $reward->points_cost;
            if ($balance < $cost) {
                return ['ok' => false, 'status' => 422, 'error' => 'Insufficient points balance'];
            }

            $voucherCode = 'VCH-'.strtoupper(Str::random(8));
            $ledgerId = DB::table('loyalty_points_ledger')->insertGetId([
                'member_account_id' => $memberId,
                'event_key' => 'REDEEM:'.$voucherCode,
                'points_delta' => -$cost,
                'reason' => 'Redeem reward: '.$reward->reward_code,
                'entry_type' => 'redeem',
                'reference_type' => 'loyalty_rewards',
                'reference_id' => (string) $reward->id,
                'note' => 'Voucher '.$voucherCode,
                'created_at' => $now,
            ]);

            if ($reward->stock_qty !== null) {
                DB::table('loyalty_rewards')->where('id', $reward->id)->decrement('stock_qty');
            }

            $redemptionId = DB::table('loyalty_redemptions')->insertGetId([
                'member_account_id' => $memberId,
                'reward_id' => $reward->id,
                'ledger_entry_id' => $ledgerId,
                'points_spent' => $cost,
                'status' => 'pending',
                'voucher_code' => $voucherCode,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [
                'ok' => true,
                'status' => 201,
                'redemption_id' => $redemptionId,
                'voucher_code' => $voucherCode,
                'points_spent' => $cost,
                'remaining_balance' => $balance - $cost,
                'reward_title' => (string) $reward->title,
            ];
        });
    }
}
