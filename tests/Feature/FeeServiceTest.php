<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\ServiceCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeeServiceTest extends TestCase
{
    use RefreshDatabase;

    private function ownerToken(): string
    {
        $this->seed(DatabaseSeeder::class);

        return $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'owner123'])->assertOk()->json('accessToken');
    }

    public function test_fee_adds_balance_and_profit_and_can_be_voided(): void
    {
        $token = $this->ownerToken();
        $bri = CashAccount::where('code', 'BRI')->firstOrFail();
        $start = (int) $bri->balance;

        foreach (['FEE_BRILINK' => 7000, 'JASA_TRANSFER' => 5000] as $code => $fee) {
            $id = $this->withToken($token)->postJson('/api/v1/agent-transactions', [
                'serviceCatalogId' => ServiceCatalog::where('code', $code)->value('id'),
                'paymentAccountId' => $bri->id,
                'nominal' => $fee,
                'notes' => 'uji',
            ])->assertCreated()->assertJsonPath('netProfit', $fee)->assertJsonPath('nominal', 0)->json('id');
        }

        $this->assertSame($start + 12000, (int) $bri->fresh()->balance);
        $this->withToken($token)->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('agentStats.today.netProfit', 12000)
            ->assertJsonPath('agentStats.today.omzet', 0);

        $this->withToken($token)->postJson("/api/v1/agent-transactions/{$id}/void", ['reason' => 'salah'])->assertSuccessful();
        $this->assertSame($start + 7000, (int) $bri->fresh()->balance);
        $this->withToken($token)->getJson('/api/v1/dashboard/summary')->assertJsonPath('agentStats.today.netProfit', 7000);
    }

    public function test_ticket_profit_is_total_paid_minus_cost(): void
    {
        $token = $this->ownerToken();
        $kai = CashAccount::where('code', 'KAI')->firstOrFail();
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $kaiStart = (int) $kai->balance;
        $laciStart = (int) $laci->balance;

        $this->withToken($token)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => ServiceCatalog::where('code', 'TIKET')->value('id'),
            'sourceAccountId' => $kai->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 150000,
            'adminAgent' => 10000,
        ])->assertCreated()->assertJsonPath('netProfit', 10000)->assertJsonPath('customerTotal', 160000);

        $this->assertSame($kaiStart - 150000, (int) $kai->fresh()->balance);
        $this->assertSame($laciStart + 160000, (int) $laci->fresh()->balance);
    }

    public function test_other_services_still_require_source_account(): void
    {
        $token = $this->ownerToken();

        $this->withToken($token)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => ServiceCatalog::where('code', 'SETOR_TUNAI')->value('id'),
            'nominal' => 100000,
        ])->assertStatus(400);
    }
}
