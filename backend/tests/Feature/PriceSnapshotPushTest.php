<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PriceSnapshotPushTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_managers_queue_a_price_request_and_only_a_matching_push_completes_it(): void
    {
        $this->freezeTime();
        $token = str_repeat('p', 40);
        config(['popstar.sync_api_token' => $token]);
        $staff = function (string $role): StaffUser {
            return StaffUser::query()->create([
                'name' => $role, 'role' => $role, 'email' => $role.'@example.test',
                'password' => Hash::make('fixture-password'), 'is_active' => true,
            ]);
        };
        $web = '/api/crm/price-sync-request';
        $agent = '/api/sync/v1/price-request';
        $this->postJson($agent)->assertUnauthorized();
        $this->postJson($web)->assertUnauthorized();
        $this->actingAs($staff('sales'), 'staff')->postJson($web)->assertForbidden();
        $this->actingAs($staff('manager'), 'staff');

        $id = $this->postJson($web)->assertAccepted()->assertJsonPath('status', 'queued')->json('request_id');
        $this->postJson($web)->assertAccepted()->assertJsonPath('request_id', $id);
        $this->withToken($token)->postJson($agent)->assertOk()->assertJsonPath('request_id', $id);
        $this->withToken($token)->postJson($agent)->assertOk()->assertJsonPath('request_id', null);
        $this->getJson($web)->assertOk()->assertJsonPath('status', 'running');

        $batch = [
            'source' => 'BPLUS', 'batch_id' => '8eb66cbe-cce7-49fd-914c-a91674926ad3',
            'records' => [['price_key' => '101', 'sku' => 'SK1', 'goods' => 'GO1', 'name' => 'สินค้า', 'price' => '42.5000']],
        ];
        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)->assertOk();
        $this->getJson($web)->assertOk()->assertJsonPath('status', 'running');
        $batch['batch_id'] = $id;
        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)->assertOk();
        $this->getJson($web)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('rows', 1);
        $this->withToken($token)->postJson($agent)->assertOk()->assertJsonPath('request_id', null);

        $next = $this->postJson($web)->assertAccepted()->json('request_id');
        $this->withToken($token)->postJson($agent)->assertOk()->assertJsonPath('request_id', $next);
        $this->withToken($token)->patchJson($agent, ['request_id' => $next])->assertOk();
        $this->getJson($web)->assertOk()->assertJsonPath('status', 'failed');
    }

    public function test_authenticated_push_replaces_price_book_zero_and_acknowledges_replay(): void
    {
        $this->freezeTime();
        $token = str_repeat('t', 40);
        config(['popstar.sync_api_token' => $token]);
        foreach (['0', '1'] as $book) {
            DB::table('erp_product_prices')->insert([
                'source_system' => 'BPLUS', 'price_book_code' => $book, 'erp_price_key' => 'old',
                'erp_product_code' => 'old', 'goods_code' => 'old', 'product_name' => 'Old', 'price' => 19,
            ]);
        }
        $batch = [
            'source' => 'BPLUS', 'batch_id' => '8eb66cbe-cce7-49fd-914c-a91674926ad3',
            'records' => [['price_key' => '101', 'sku' => 'SK1', 'goods' => 'GO1', 'name' => 'สินค้า', 'price' => '42.5000']],
        ];

        $this->postJson('/api/sync/v1/prices', $batch)->assertUnauthorized();
        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)
            ->assertOk()->assertJsonPath('received', 1)->assertJsonPath('already_processed', false);
        $this->assertDatabaseMissing('erp_product_prices', ['price_book_code' => '0', 'erp_price_key' => 'old']);
        $this->assertDatabaseHas('erp_product_prices', ['price_book_code' => '1', 'erp_price_key' => 'old']);
        $this->assertDatabaseHas('erp_product_prices', ['price_book_code' => '0', 'goods_code' => 'GO1', 'price' => 42.5]);
        $this->assertDatabaseHas('erp_price_snapshots', ['source_system' => 'BPLUS', 'price_book_code' => '0', 'row_count' => 1]);

        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)
            ->assertOk()->assertJsonPath('already_processed', true);
        $batch['records'][0]['price'] = '30.00';
        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)->assertConflict();
        $batch['records'] = [];
        $this->withToken($token)->postJson('/api/sync/v1/prices', $batch)->assertUnprocessable();
        $this->assertDatabaseHas('erp_product_prices', ['price_book_code' => '0', 'goods_code' => 'GO1', 'price' => 42.5]);
    }
}
