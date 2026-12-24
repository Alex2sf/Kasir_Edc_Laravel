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
        $this->assertStringContainsString('barcode,name,category,hpp,sell_price,stock,min_stock,wholesale_price,wholesale_min_qty', $template->getContent());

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

    public function test_import_accepts_indonesian_headers_and_skips_instruction_rows(): void
    {
        // Mirip file "Produk update brilink": 3 baris petunjuk, header Indonesia, kolom yang tidak dipakai.
        $csv = "KETIKKAN / EDIT PRODUK HANYA DI BARIS BERWARNA HIJAU,,,,,,,,,\n"
            ."JANGAN MENGUBAH HEADER (KUNING) DAN BARIS MERAH,,,,,,,,,\n"
            ."Kategori wajib: voucher / produk / elektronik (harus sama persis),,,,,,,,,\n"
            ."Barcode,Nama Produk,IMEI / Serial,Kategori,Jenis Produk,Harga Beli,Harga Jual,Harga Grosir,Minimal Grosir,Stok\n"
            ."1212447782135,PARFUME AZZAM ,,produk,PARFUME,26000,35000,33000,3,46\n"
            ."7725588990013,PERAUT PENSIL BULAN,,produk,,1500,3000,2500,6,0\n"
            ."0000000000250,SISIR RAMBUT KECIL,,produk,,2000,5000,0,0,7\n"
            ."0000000000251,SISIR RAMBUT KECIL,,produk,,2500,5000,0,0,3\n";

        $this->upload($csv, $this->ownerToken)->assertOk()->assertJson(['created' => 4, 'updated' => 0]);

        $parfum = Product::where('barcode', '1212447782135')->firstOrFail();
        $this->assertSame('PARFUME AZZAM', $parfum->name);
        $this->assertSame('PARFUME', $parfum->category);
        $this->assertSame(26000, $parfum->hpp);
        $this->assertSame(35000, $parfum->sell_price);
        $this->assertSame(46, $parfum->stock);
        $this->assertSame(5, $parfum->min_stock);
        $this->assertSame(33000, $parfum->wholesale_price);
        $this->assertSame(3, $parfum->wholesale_min_qty);

        $this->assertSame('Umum', Product::where('barcode', '7725588990013')->firstOrFail()->category);
        $this->assertSame('0000000000250', Product::where('barcode', '0000000000250')->firstOrFail()->barcode);
        $this->assertSame(2, Product::where('name', 'SISIR RAMBUT KECIL')->count());
    }

    public function test_import_warns_about_suspicious_wholesale_and_keeps_existing_values(): void
    {
        $csv = "Barcode,Nama Produk,Harga Beli,Harga Jual,Harga Grosir,Minimal Grosir,Stok\n"
            ."111,GROSIR SALAH KETIK,20050,30000,2900,3,5\n"
            ."222,GROSIR TANPA MINIMAL,5000,10000,9000,0,5\n"
            ."333,GROSIR BENAR,5000,10000,8000,6,5\n";

        $res = $this->upload($csv, $this->ownerToken)->assertOk()->assertJson(['created' => 3]);
        $this->assertCount(2, $res->json('warnings'));
        $this->assertStringContainsString('di bawah modal', $res->json('warnings.0'));

        $this->assertSame(0, Product::where('barcode', '111')->firstOrFail()->wholesale_price);
        $this->assertFalse(Product::where('barcode', '222')->firstOrFail()->hasWholesale());
        $this->assertTrue(Product::where('barcode', '333')->firstOrFail()->hasWholesale());

        // File tanpa kolom grosir tidak menghapus harga grosir yang sudah tersimpan.
        $this->upload("Barcode,Nama Produk,Harga Jual\n333,GROSIR BENAR,11000\n", $this->ownerToken)
            ->assertOk()->assertJson(['updated' => 1, 'warnings' => []]);
        $p = Product::where('barcode', '333')->firstOrFail();
        $this->assertSame([11000, 8000, 6, 5], [$p->sell_price, $p->wholesale_price, $p->wholesale_min_qty, $p->stock]);
    }

    public function test_import_recognizes_other_header_variants(): void
    {
        // Pemisah titik koma, header campuran huruf besar/spasi, kolom "Kategori" dipakai karena tidak ada "Jenis".
        $csv = "Kode Barang;Nama Barang;Kategori;Modal;Harga Jual;Jumlah Stok;Stok Minimum\n"
            ."9990001112223;Lem Kertas;ATK;1.500;3.000;12;4\n";

        $this->upload($csv, $this->ownerToken)->assertOk()->assertJson(['created' => 1]);

        $p = Product::where('barcode', '9990001112223')->firstOrFail();
        $this->assertSame('Lem Kertas', $p->name);
        $this->assertSame('ATK', $p->category);
        $this->assertSame(1500, $p->hpp);
        $this->assertSame(3000, $p->sell_price);
        $this->assertSame(12, $p->stock);
        $this->assertSame(4, $p->min_stock);
    }

    public function test_import_rejects_barcode_damaged_into_scientific_notation(): void
    {
        $before = Product::count();
        $csv = "Barcode,Nama Produk,Harga Beli,Harga Jual,Stok\n"
            ."1.21245E+12,PARFUME RUSAK,1000,2000,1\n";

        $res = $this->upload($csv, $this->ownerToken)->assertStatus(422);
        $this->assertStringContainsString('bentuk ilmiah', $res->json('message'));
        $this->assertSame($before, Product::count());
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
