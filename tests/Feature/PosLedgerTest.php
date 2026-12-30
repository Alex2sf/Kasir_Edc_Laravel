<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use App\Models\ServiceCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class PosLedgerTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $ownerRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'owner',
            'password' => 'owner123',
        ])->assertOk();
        $this->ownerToken = $ownerRes->json('accessToken');

        $cashierRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir',
            'password' => 'kasir123',
        ])->assertOk();
        $this->cashierToken = $cashierRes->json('accessToken');
    }

    public function test_setor_tarik_ppob_and_void_ledger_math(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $bri = CashAccount::where('code', 'BRI')->firstOrFail();
        $gobuy = CashAccount::where('code', 'GOBUY')->firstOrFail();
        $setor = ServiceCatalog::where('code', 'SETOR_TUNAI')->firstOrFail();
        $tarik = ServiceCatalog::where('code', 'TARIK_TUNAI')->firstOrFail();
        $pulsa = ServiceCatalog::where('code', 'PULSA')->firstOrFail();

        $laciInit = $laci->balance;
        $briInit = $bri->balance;
        $gobuyInit = $gobuy->balance;

        // 1. Setor Tunai Rp 200.000 -> BRI -201.000, Laci +204.000 (admin bank dipotong dari profit), Profit 3.000
        $res1 = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $setor->id,
            'sourceAccountId' => $bri->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 200000,
        ])->assertCreated();

        $this->assertSame(1000, $res1->json('adminBank'));
        $this->assertSame(4000, $res1->json('adminAgent'));
        $this->assertSame(3000, $res1->json('netProfit'));
        $this->assertSame(204000, $res1->json('customerTotal'));
        $this->assertSame($briInit - 201000, $bri->fresh()->balance);
        $this->assertSame($laciInit + 204000, $laci->fresh()->balance);

        // 2. Tarik Tunai Rp 200.000 (tanpa admin bank) -> BRI +200.000, Laci -196.000, Profit 4.000
        $res2 = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $tarik->id,
            'sourceAccountId' => $bri->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 200000,
            'withdrawFeeMode' => 'DEDUCT_FROM_CASH',
        ])->assertCreated();

        $this->assertSame(0, $res2->json('adminBank'));
        $this->assertSame(4000, $res2->json('netProfit'));
        $this->assertSame(196000, $res2->json('customerTotal'));
        $this->assertSame($briInit - 1000, $bri->fresh()->balance);
        $this->assertSame($laciInit + 8000, $laci->fresh()->balance);

        // 3. PPOB Pulsa Rp 50.000 -> GoBuy -50.000, Laci +52.000, then VOID reverses both
        $res3 = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $pulsa->id,
            'sourceAccountId' => $gobuy->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 50000,
        ])->assertCreated();

        $this->assertSame($gobuyInit - 50000, $gobuy->fresh()->balance);
        $this->assertSame($laciInit + 60000, $laci->fresh()->balance);

        $this->withToken($this->ownerToken)->postJson("/api/v1/agent-transactions/{$res3->json('id')}/void", [
            'reason' => 'Salah nomor pelanggan',
        ])->assertOk();

        $this->assertSame($gobuyInit, $gobuy->fresh()->balance);
        $this->assertSame($laciInit + 8000, $laci->fresh()->balance);
    }

    public function test_ppob_uses_modal_and_total_bayar_without_owner_pin(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $gobuy = CashAccount::where('code', 'GOBUY')->firstOrFail();
        $pulsa = ServiceCatalog::where('code', 'PULSA')->firstOrFail();
        $topup = ServiceCatalog::where('code', 'TOPUP_EWALLET')->firstOrFail();

        $this->assertSame('TRANSFER_SETOR', $topup->category);

        $laciInit = $laci->balance;
        $gobuyInit = $gobuy->balance;

        // Pulsa modal 5.025, total bayar 8.000 (adminAgent = profit 2.975), kasir tanpa PIN
        $res = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $pulsa->id,
            'sourceAccountId' => $gobuy->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 5025,
            'adminBank' => 700,
            'adminAgent' => 2975,
        ])->assertCreated();

        $this->assertSame(0, $res->json('adminBank'));
        $this->assertSame(2975, $res->json('netProfit'));
        $this->assertSame(8000, $res->json('customerTotal'));
        $this->assertFalse($res->json('isCustomFee'));
        $this->assertSame($gobuyInit - 5025, $gobuy->fresh()->balance);
        $this->assertSame($laciInit + 8000, $laci->fresh()->balance);
    }

    public function test_cashier_custom_fee_requires_owner_pin_and_debt_flow(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $bri = CashAccount::where('code', 'BRI')->firstOrFail();
        $setor = ServiceCatalog::where('code', 'SETOR_TUNAI')->firstOrFail();

        // Rejected without PIN
        $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $setor->id,
            'sourceAccountId' => $bri->id,
            'nominal' => 100000,
            'adminBank' => 1000,
            'adminAgent' => 2000,
        ])->assertStatus(403);

        // Allowed with valid Owner PIN
        $custom = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $setor->id,
            'sourceAccountId' => $bri->id,
            'nominal' => 100000,
            'adminBank' => 1000,
            'adminAgent' => 2000,
            'ownerPin' => '123456',
        ])->assertCreated();
        $this->assertTrue($custom->json('isCustomFee'));

        // Debt transaction + settlement
        $laciBefore = $laci->fresh()->balance;
        $debt = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $setor->id,
            'sourceAccountId' => $bri->id,
            'nominal' => 100000,
            'isDebt' => true,
            'customerName' => 'Pak Budi',
        ])->assertCreated();

        $this->assertSame($laciBefore, $laci->fresh()->balance);

        $this->withToken($this->cashierToken)->postJson("/api/v1/agent-transactions/{$debt->json('id')}/settle-debt", [
            'paymentAccountId' => $laci->id,
        ])->assertOk();

        $this->assertSame($laciBefore + 104000, $laci->fresh()->balance);
    }

    public function test_transfer_physical_pos_and_excel_export(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $bri = CashAccount::where('code', 'BRI')->firstOrFail();
        $bni = CashAccount::where('code', 'BNI')->firstOrFail();

        $briBefore = $bri->balance;
        $bniBefore = $bni->balance;

        $this->withToken($this->ownerToken)->postJson('/api/v1/cash-accounts/transfer', [
            'fromAccountId' => $bri->id,
            'toAccountId' => $bni->id,
            'amount' => 300000,
            'transferFee' => 0,
        ])->assertOk();

        $this->assertSame($briBefore - 300000, $bri->fresh()->balance);
        $this->assertSame($bniBefore + 300000, $bni->fresh()->balance);

        // Insufficient balance rejected with 400
        $this->withToken($this->ownerToken)->postJson('/api/v1/cash-accounts/transfer', [
            'fromAccountId' => $bni->id,
            'toAccountId' => $bri->id,
            'amount' => 999999999,
        ])->assertStatus(400);

        // Barcode lookup & physical sale
        $prodRes = $this->withToken($this->cashierToken)
            ->getJson('/api/v1/products/by-barcode/8991001000028')
            ->assertOk();
        $prodId = $prodRes->json('id');
        $stockBefore = Product::findOrFail($prodId)->stock;
        $laciBefore = $laci->fresh()->balance;

        $sale = $this->withToken($this->cashierToken)->postJson('/api/v1/physical-sales', [
            'items' => [['productId' => $prodId, 'qty' => 2]],
            'paymentAccountId' => $laci->id,
        ])->assertCreated();

        $this->assertSame(52000, $sale->json('subtotal'));
        $this->assertSame(5000, $sale->json('totalProfit'));
        $this->assertSame($stockBefore - 2, Product::findOrFail($prodId)->stock);
        $this->assertSame($laciBefore + 52000, $laci->fresh()->balance);

        // Dashboard, WhatsApp, and Excel export
        $this->withToken($this->ownerToken)->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonCount(13, 'accounts');

        $this->withToken($this->ownerToken)->getJson('/api/v1/service-catalogs')
            ->assertOk()
            ->assertJsonCount(12);

        $excel = $this->withToken($this->ownerToken)->get('/api/v1/reports/export-excel');
        $excel->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $excel->headers->get('Content-Type')
        );

        $content = $excel->getContent();
        $this->assertSame('PK', substr((string) $content, 0, 2));

        $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($tmp, $content);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);
        $this->assertNotFalse($zip->locateName('xl/workbook.xml'));
        $this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
        $this->assertNotFalse($zip->locateName('xl/worksheets/sheet4.xml'));
        $zip->close();
        @unlink($tmp);
    }
}
