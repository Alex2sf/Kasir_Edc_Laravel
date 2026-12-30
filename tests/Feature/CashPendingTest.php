<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\ServiceCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashPendingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpToken(): array
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'owner123'])->assertOk()->json('accessToken');
        $bri = CashAccount::where('code', 'BRI')->firstOrFail();
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $payload = [
            'serviceCatalogId' => ServiceCatalog::where('code', 'TARIK_TUNAI')->value('id'),
            'sourceAccountId' => $bri->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 100000,
            'adminBank' => 0,
            'adminAgent' => 5000,
            'customerName' => 'Budi',
            'cashPending' => true,
        ];

        return [$token, $bri, $laci, $payload];
    }

    public function test_cash_leaves_drawer_only_when_customer_takes_it(): void
    {
        [$token, $bri, $laci, $payload] = $this->setUpToken();
        $briStart = (int) $bri->balance;
        $laciStart = (int) $laci->balance;

        $id = $this->withToken($token)->postJson('/api/v1/agent-transactions', $payload)
            ->assertCreated()->assertJsonPath('cashPending', true)->json('id');
        $this->assertSame($briStart + 100000, (int) $bri->fresh()->balance);
        $this->assertSame($laciStart, (int) $laci->fresh()->balance);
        $this->withToken($token)->getJson('/api/v1/agent-transactions?cashPendingOnly=true')->assertJsonCount(1);

        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/hand-over-cash")
            ->assertSuccessful()->assertJsonPath('cashPending', false);
        $this->assertSame($laciStart - 95000, (int) $laci->fresh()->balance);
        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/hand-over-cash")->assertStatus(400);

        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/void", ['reason' => 'uji'])->assertSuccessful();
        $this->assertSame($briStart, (int) $bri->fresh()->balance);
        $this->assertSame($laciStart, (int) $laci->fresh()->balance);
    }

    public function test_void_before_pickup_and_name_is_required(): void
    {
        [$token, $bri, $laci, $payload] = $this->setUpToken();
        $laciStart = (int) $laci->balance;

        $this->withToken($token)->postJson('/api/v1/agent-transactions', ['customerName' => ''] + $payload)->assertStatus(400);

        $id = $this->withToken($token)->postJson('/api/v1/agent-transactions', $payload)->assertCreated()->json('id');
        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/void", ['reason' => 'uji'])->assertSuccessful();
        $this->assertSame($laciStart, (int) $laci->fresh()->balance);
        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/hand-over-cash")->assertStatus(400);
    }
}
