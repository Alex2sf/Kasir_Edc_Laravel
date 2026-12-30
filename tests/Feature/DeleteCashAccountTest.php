<?php

namespace Tests\Feature;

use App\Models\AccountMutation;
use App\Models\CashAccount;
use App\Models\ServiceCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteCashAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->loginAs('owner', 'owner123');
    }

    private function loginAs(string $username, string $password): void
    {
        $this->withToken($this->postJson('/api/v1/auth/login', compact('username', 'password'))->assertOk()->json('accessToken'));
    }

    private function createAccount(int $balance = 0): string
    {
        return $this->postJson('/api/v1/cash-accounts', [
            'code' => 'GAS', 'name' => 'Gas', 'type' => 'BANK', 'initialBalance' => $balance,
        ])->assertCreated()->json('id');
    }

    public function test_unused_account_is_removed_and_protected_ones_are_refused(): void
    {
        $id = $this->createAccount();
        $this->deleteJson("/api/v1/cash-accounts/{$id}")->assertOk()->assertJsonPath('archived', false);
        $this->assertNull(CashAccount::find($id));

        $withBalance = $this->createAccount(5000);
        $this->deleteJson("/api/v1/cash-accounts/{$withBalance}")->assertStatus(400);

        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $laci->update(['balance' => 0]);
        $this->deleteJson("/api/v1/cash-accounts/{$laci->id}")->assertStatus(400);
    }

    public function test_used_account_keeps_history_and_can_be_recreated(): void
    {
        $id = $this->createAccount(5000);
        $this->postJson("/api/v1/cash-accounts/{$id}/adjust-initial", ['newBalance' => 0])->assertOk();
        $this->deleteJson("/api/v1/cash-accounts/{$id}")->assertOk()->assertJsonPath('archived', true);

        $this->assertNotContains($id, array_column($this->getJson('/api/v1/cash-accounts')->json(), 'id'));
        $this->assertSame(2, AccountMutation::where('cash_account_id', $id)->count());
        $this->postJson('/api/v1/cash-accounts/operational', [
            'cashAccountId' => $id, 'type' => 'OPERATIONAL_IN', 'amount' => 1000, 'description' => 'uji',
        ])->assertStatus(400);

        $this->assertSame($id, $this->createAccount(7000));
        $this->assertSame(7000, (int) CashAccount::find($id)->balance);
    }

    public function test_pending_cash_blocks_delete_and_cashier_is_forbidden(): void
    {
        $id = $this->createAccount();
        $this->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => ServiceCatalog::where('code', 'TARIK_TUNAI')->value('id'),
            'sourceAccountId' => CashAccount::where('code', 'BRI')->value('id'),
            'paymentAccountId' => $id,
            'nominal' => 100000,
            'customerName' => 'Budi',
            'cashPending' => true,
        ])->assertCreated();
        $this->deleteJson("/api/v1/cash-accounts/{$id}")->assertStatus(400);

        $this->loginAs('kasir', 'kasir123');
        $kai = CashAccount::where('code', 'KAI')->value('id');
        $this->deleteJson("/api/v1/cash-accounts/{$kai}")->assertForbidden();
    }
}
