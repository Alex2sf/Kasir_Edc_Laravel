<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WholesalePriceTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->ownerToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'owner',
            'password' => 'owner123',
        ])->assertOk()->json('accessToken');

        $id = $this->withToken($this->ownerToken)->postJson('/api/v1/products', [
            'name' => 'Parfume Grosir', 'hpp' => 26000, 'sellPrice' => 35000,
            'wholesalePrice' => 33000, 'wholesaleMinQty' => 3, 'stock' => 20,
        ])->assertCreated()->json('id');
        $this->product = Product::findOrFail($id);
    }

    private function sell(int $qty, ?string $priceType): TestResponse
    {
        return $this->withToken($this->ownerToken)->postJson('/api/v1/physical-sales', [
            'items' => [array_filter(['productId' => $this->product->id, 'qty' => $qty, 'priceType' => $priceType])],
        ]);
    }

    public function test_wholesale_and_retail_prices_flow_into_totals_and_cash(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $before = $laci->balance;

        $res = $this->sell(3, 'WHOLESALE')->assertCreated();
        $this->assertSame(99000, $res->json('subtotal'));
        $this->assertSame(21000, $res->json('totalProfit'));
        $this->assertSame('WHOLESALE', $res->json('items.0.priceType'));
        $this->assertSame(33000, $res->json('items.0.sellPrice'));

        // Kasir tetap boleh memilih eceran walau jumlahnya cukup; tanpa priceType = eceran.
        $this->assertSame(105000, $this->sell(3, 'RETAIL')->assertCreated()->json('subtotal'));
        $this->assertSame(105000, $this->sell(3, null)->assertCreated()->json('subtotal'));

        $this->assertSame($before + 309000, $laci->fresh()->balance);
    }

    public function test_wholesale_is_rejected_below_minimum_or_when_not_available(): void
    {
        $this->sell(2, 'WHOLESALE')->assertStatus(400);

        $this->withToken($this->ownerToken)
            ->patchJson("/api/v1/products/{$this->product->id}", ['wholesaleMinQty' => 0])->assertOk();
        $this->sell(5, 'WHOLESALE')->assertStatus(400);

        $this->assertSame(20, $this->product->fresh()->stock);
    }

    public function test_same_product_cannot_mix_price_types(): void
    {
        $this->withToken($this->ownerToken)->postJson('/api/v1/physical-sales', ['items' => [
            ['productId' => $this->product->id, 'qty' => 3, 'priceType' => 'WHOLESALE'],
            ['productId' => $this->product->id, 'qty' => 1, 'priceType' => 'RETAIL'],
        ]])->assertStatus(400);
    }
}
