<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use App\Models\StockMovement;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestockBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_restock_updates_stock_and_prices_atomically(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'owner123'])->assertOk()->json('accessToken');
        [$a, $b] = Product::orderBy('name')->take(2)->get()->all();
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $laci->update(['balance' => 1000000]);
        $line = fn (string $id) => ['productId' => $id, 'qty' => 10, 'hpp' => 35000, 'sellPrice' => 50000, 'wholesalePrice' => 40000, 'wholesaleMinQty' => 3];

        $this->withToken($token)->postJson('/api/v1/products/restock-batch', ['cashAccountId' => $laci->id, 'items' => [$line($a->id), $line($b->id)]])
            ->assertOk()->assertJsonPath('updated', 2);

        $this->assertSame(300000, (int) $laci->fresh()->balance);
        $fresh = $a->fresh();
        $this->assertSame($a->stock + 10, (int) $fresh->stock);
        $this->assertSame(50000, (int) $fresh->sell_price);
        $this->assertSame(40000, (int) $fresh->wholesale_price);
        $this->assertSame(2, StockMovement::where('notes', 'Belanja stok')->count());

        // Satu baris gagal = tidak ada yang tersimpan.
        $this->withToken($token)->postJson('/api/v1/products/restock-batch', ['cashAccountId' => $laci->id, 'items' => [$line($a->id), $line('00000000-0000-0000-0000-000000000000')]])
            ->assertNotFound();
        $this->assertSame($a->stock + 10, (int) $a->fresh()->stock);

        // Saldo kurang (butuh 350.000, sisa 300.000): stok dan kas tidak berubah.
        $this->withToken($token)->postJson('/api/v1/products/restock-batch', ['cashAccountId' => $laci->id, 'items' => [$line($a->id)]])
            ->assertStatus(400);
        $this->assertSame($a->stock + 10, (int) $a->fresh()->stock);
        $this->assertSame(300000, (int) $laci->fresh()->balance);
    }
}
