<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ProductCsvTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->ownerToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'owner',
            'password' => 'owner123',
        ])->assertOk()->json('accessToken');

        $this->cashierToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir',
            'password' => 'kasir123',
        ])->assertOk()->json('accessToken');
    }

    private function upload(string $csv, string $token): \Illuminate\Testing\TestResponse
    {
        return $this->withToken($token)->post('/api/v1/products-csv/import', [
            'file' => UploadedFile::fake()->createWithContent('barang.csv', $csv),
        ], ['Accept' => 'application/json']);
    }

    public function test_template_and_export_use_database_column_names(): void
    {
        $template = $this->withToken($this->ownerToken)->get('/api/v1/products-csv/template');
        $template->assertOk();
        $this->assertStringContainsString('barcode,name,category,hpp,sell_price,stock,min_stock', $template->getContent());

        $export = $this->withToken($this->ownerToken)->get('/api/v1/products-csv/export');
        $export->assertOk();
        $this->assertStringContainsString('Kartu Perdana Telkomsel 3GB', $export->getContent());
        $this->assertStringContainsString('8991001000011', $export->getContent());
    }

    public function test_import_creates_updates_and_records_stock_movements(): void
    {
        $existing = Product::where('barcode', '8991001000011')->firstOrFail();

        // Delimiter titik koma + angka berformat ribuan, seperti hasil Excel regional Indonesia.
        $csv = "barcode;name;category;hpp;sell_price;stock;min_stock\n"
            ."8991001000011;Perdana Telkomsel Baru;Kartu Perdana;19.000;27.000;30;5\n"
            .";Permen Mint;Umum;500;1000;40;10\n";

        $this->upload($csv, $this->ownerToken)
            ->assertOk()
            ->assertJson(['created' => 1, 'updated' => 1]);

        $existing->refresh();
        $this->assertSame('Perdana Telkomsel Baru', $existing->name);
        $this->assertSame(19000, $existing->hpp);
        $this->assertSame(27000, $existing->sell_price);
        $this->assertSame(30, $existing->stock);
        $this->assertTrue(StockMovement::where('product_id', $existing->id)->where('type', 'OPNAME')->where('stock_after', 30)->exists());

        $new = Product::where('name', 'Permen Mint')->firstOrFail();
        $this->assertSame(40, $new->stock);
        $this->assertTrue(StockMovement::where('product_id', $new->id)->where('type', 'RESTOCK')->where('qty_change', 40)->exists());
    }

    public function test_import_reads_windows_1252_csv_and_roundtrips_export(): void
    {
        // "Café" disimpan sebagai Windows-1252 (byte 0xE9), bukan UTF-8.
        $csv = mb_convert_encoding("barcode;name;category;hpp;sell_price;stock;min_stock\n;Café Sachet;Umum;1000;2000;5;1\n", 'Windows-1252', 'UTF-8');
        $this->upload($csv, $this->ownerToken)->assertOk()->assertJson(['created' => 1]);
        $this->assertNotNull(Product::where('name', 'Café Sachet')->first());

        // Hasil ekspor bisa langsung diimpor ulang tanpa perubahan jumlah barang.
        $count = Product::count();
        $export = $this->withToken($this->ownerToken)->get('/api/v1/products-csv/export')->getContent();
        $this->upload($export, $this->ownerToken)->assertOk()->assertJson(['created' => 0]);
        $this->assertSame($count, Product::count());
    }

    public function test_import_with_invalid_row_saves_nothing(): void
    {
        $before = Product::count();
        $csv = "barcode,name,category,hpp,sell_price,stock,min_stock\n"
            .",Barang Valid,Umum,1000,2000,5,1\n"
            .",,Umum,1000,2000,5,1\n"
            .",Barang Salah,Umum,abc,2000,5,1\n";

        $res = $this->upload($csv, $this->ownerToken)->assertStatus(422);
        $this->assertStringContainsString('Baris 3', $res->json('message'));
        $this->assertStringContainsString('Baris 4', $res->json('message'));
        $this->assertSame($before, Product::count());
    }

    public function test_import_rejects_unknown_header_and_cashier(): void
    {
        $this->upload("foo,bar\n1,2\n", $this->ownerToken)->assertStatus(422);
        $this->upload("name\nX\n", $this->cashierToken)->assertStatus(403);
        $this->withToken($this->cashierToken)->get('/api/v1/products-csv/export')->assertStatus(403);
    }

    public function test_delete_removes_unsold_product_but_archives_sold_product(): void
    {
        $sold = Product::where('barcode', '8991001000011')->firstOrFail();
        $unsold = Product::create([
            'barcode' => 'TEST-DEL-1', 'name' => 'Barang Tidak Laku', 'category' => 'Umum',
            'hpp' => 1000, 'sell_price' => 2000, 'stock' => 3, 'min_stock' => 1, 'is_active' => true,
        ]);

        $this->withToken($this->cashierToken)->postJson('/api/v1/physical-sales', [
            'items' => [['productId' => $sold->id, 'qty' => 1]],
        ])->assertCreated();

        $this->withToken($this->ownerToken)->deleteJson("/api/v1/products/{$unsold->id}")
            ->assertOk()->assertJson(['deleted' => true]);
        $this->assertNull(Product::find($unsold->id));

        $this->withToken($this->ownerToken)->deleteJson("/api/v1/products/{$sold->id}")
            ->assertOk()->assertJson(['deleted' => false, 'archived' => true]);
        $this->assertFalse(Product::find($sold->id)->is_active);

        $this->withToken($this->cashierToken)->deleteJson("/api/v1/products/{$sold->id}")->assertStatus(403);
    }
}
