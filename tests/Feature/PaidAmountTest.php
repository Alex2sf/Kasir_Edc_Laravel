<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaidAmountTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_amount_is_recorded_but_only_subtotal_enters_cash(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->withToken($this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'owner123'])->assertOk()->json('accessToken'));
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $start = (int) $laci->balance;
        $product = Product::where('stock', '>=', 3)->firstOrFail();
        $price = (int) $product->sell_price;
        $sale = ['items' => [['productId' => $product->id, 'qty' => 1]]];

        $this->postJson('/api/v1/physical-sales', $sale + ['paidAmount' => $price - 1])->assertStatus(400);
        $this->assertSame($start, (int) $laci->fresh()->balance);

        $this->postJson('/api/v1/physical-sales', $sale + ['paidAmount' => $price + 5000])
            ->assertCreated()->assertJsonPath('paidAmount', $price + 5000);
        $this->assertSame($start + $price, (int) $laci->fresh()->balance);

        $this->postJson('/api/v1/physical-sales', $sale)->assertCreated()->assertJsonPath('paidAmount', null);
        $this->postJson('/api/v1/physical-sales', $sale + ['isDebt' => true, 'customerName' => 'Budi', 'paidAmount' => 1])
            ->assertCreated()->assertJsonPath('paidAmount', null);
    }
}
