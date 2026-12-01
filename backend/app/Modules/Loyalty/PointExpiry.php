<?php

namespace App\Modules\Loyalty;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expires points first-in-first-out: every spend, reversal or earlier expiry uses up the oldest
 * earned points first, and whatever is left of points older than the expiry age is written off.
 * The amount is recomputed from the whole ledger each run, so repeated runs never double-expire.
 */
final class PointExpiry
{
    public static function months(): ?int
    {
        if (! Schema::hasColumn('loyalty_rules', 'points_expire_months')) {
            return null;
        }
        $months = DB::table('loyalty_rules')->where('is_active', true)->orderByDesc('id')->value('points_expire_months');

        return $months ? (int) $months : null;
    }

    /**
     * Points that have expired (or will have, at $at) but are not yet written off.
     */
    public static function dueAt(int $memberId, int $months, Carbon $at): int
    {
        $cutoff = $at->copy()->subMonths($months);
        $earnedBeforeCutoff = (int) DB::table('loyalty_points_ledger')
            ->where('member_account_id', $memberId)
            ->where('points_delta', '>', 0)
            ->where('created_at', '<', $cutoff)
            ->sum('points_delta');
        $usedSoFar = (int) -DB::table('loyalty_points_ledger')
            ->where('member_account_id', $memberId)
            ->where('points_delta', '<', 0)
            ->sum('points_delta');

        return max(0, $earnedBeforeCutoff - $usedSoFar);
    }

    /**
     * @return array{members: int, points: int}
     */
    public static function run(bool $dryRun, ?Carbon $at = null): array
    {
        $months = self::months();
        if ($months === null) {
            return ['members' => 0, 'points' => 0];
        }
        $at ??= now();
        $cutoff = $at->copy()->subMonths($months);

        $memberIds = DB::table('loyalty_points_ledger')
            ->where('points_delta', '>', 0)
            ->where('created_at', '<', $cutoff)
            ->distinct()
            ->pluck('member_account_id');

        $members = 0;
        $points = 0;
        foreach ($memberIds as $memberId) {
            $due = self::dueAt((int) $memberId, $months, $at);
            if ($due <= 0) {
                continue;
            }
            $members++;
            $points += $due;
            if (! $dryRun) {
                $used = (int) -DB::table('loyalty_points_ledger')->where('member_account_id', $memberId)->where('points_delta', '<', 0)->sum('points_delta');
                DB::table('loyalty_points_ledger')->insertOrIgnore([
                    'member_account_id' => $memberId,
                    'event_key' => 'EXPIRE:'.$memberId.':'.$cutoff->toDateString().':'.$used,
                    'points_delta' => -$due,
                    'reason' => 'Points expired after '.$months.' months',
                    'entry_type' => 'expire',
                    'created_at' => $at,
                ]);
            }
        }

        return ['members' => $members, 'points' => $points];
    }

    /**
     * @return array{points: int, by: Carbon}|null points that will expire within $days, if any
     */
    public static function expiringSoon(int $memberId, int $days = 30): ?array
    {
        $months = self::months();
        if ($months === null) {
            return null;
        }
        $by = now()->addDays($days);
        $soon = self::dueAt($memberId, $months, $by) - self::dueAt($memberId, $months, now());

        return $soon > 0 ? ['points' => $soon, 'by' => $by] : null;
    }
}
