<?php

namespace App\Modules\ERPIntegration;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PriceSyncController
{
    private const ACTIVE_STATES = ['queued', 'running'];

    public function status(Request $request): JsonResponse
    {
        $this->authorizeStaff($request);

        return response()->json($this->state($this->control()->firstOrFail()));
    }

    public function queue(Request $request): JsonResponse
    {
        $this->authorizeStaff($request);

        $status = DB::transaction(function (): array {
            $control = $this->control()->lockForUpdate()->firstOrFail();
            $state = $this->state($control);
            if (in_array($state['status'], self::ACTIVE_STATES, true)) {
                return $state;
            }
            $this->control()->update([
                'request_id' => Str::uuid()->toString(),
                'requested_at' => now(),
                'claimed_at' => null,
                'failed_at' => null,
            ]);

            return $this->state($this->control()->firstOrFail());
        });

        return response()->json($status, 202);
    }

    public function claim(): JsonResponse
    {
        $id = DB::transaction(function (): ?string {
            $control = $this->control()->lockForUpdate()->firstOrFail();
            if (! in_array($this->state($control)['status'], self::ACTIVE_STATES, true)) {
                return null;
            }
            if ($control->claimed_at !== null && Carbon::parse($control->claimed_at)->gt(now()->subMinutes(6))) {
                return null;
            }
            $this->control()->update(['claimed_at' => now()]);

            return $control->request_id;
        });

        return response()->json(['request_id' => $id]);
    }

    public function fail(Request $request): JsonResponse
    {
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        $this->control()->where('request_id', $data['request_id'])->whereNotNull('claimed_at')->update(['failed_at' => now()]);

        return response()->json(['ok' => true]);
    }

    private function authorizeStaff(Request $request): void
    {
        abort_unless(in_array($request->user('staff')?->role, ['admin', 'manager'], true), 403);
    }

    private function control(): Builder
    {
        return DB::table('erp_price_sync_control')->where('source_system', 'BPLUS');
    }

    /** @return array{request_id: ?string, status: string, rows: ?int} */
    private function state(object $control): array
    {
        $id = $control->request_id;
        if ($id === null) {
            return ['request_id' => null, 'status' => 'idle', 'rows' => null];
        }
        $received = DB::table('sync_batches')->where('source_system', 'BPLUS')->where('kind', 'prices')->where('batch_id', $id)->value('record_count');
        $status = match (true) {
            $received !== null => 'completed',
            $control->failed_at !== null => 'failed',
            Carbon::parse($control->requested_at)->lte(now()->subMinutes(12)) => 'expired',
            $control->claimed_at !== null => 'running',
            default => 'queued',
        };

        return ['request_id' => $id, 'status' => $status, 'rows' => $received !== null ? (int) $received : null];
    }
}
