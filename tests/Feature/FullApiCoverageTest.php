<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use App\Models\Role;
use App\Models\ServiceCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class FullApiCoverageTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;

    private string $adminSaldoToken;

    private string $cashierToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->ownerToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'owner',
            'password' => 'owner123',
        ])->assertOk()->json('accessToken');

        $this->adminSaldoToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'admin',
            'password' => 'admin123',
        ])->assertOk()->json('accessToken');

        $this->cashierToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir',
            'password' => 'kasir123',
        ])->assertOk()->json('accessToken');
    }

    public function test_auth_endpoints_and_three_tier_role_guards(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJson(['status' => 'ok', 'engine' => 'laravel']);

        $this->getJson('/api/v1/auth/me')->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'owner',
            'password' => 'salah123',
        ])->assertStatus(401);

        $this->withToken($this->ownerToken)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'username' => 'owner',
                'role' => 'OWNER',
                'permissions' => ['canEditBalance' => true, 'canManageUsers' => true],
            ]);

        $this->withToken($this->adminSaldoToken)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'username' => 'admin',
                'role' => 'ADMIN_SALDO',
                'permissions' => [
                    'canEditBalance' => true,
                    'canManageProducts' => true,
                    'canVoidTransactions' => true,
                    'canManageTariffs' => false,
                    'canManageUsers' => false,
                ],
            ]);

        $this->withToken($this->cashierToken)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJson([
                'username' => 'kasir',
                'role' => 'CASHIER',
                'permissions' => [
                    'canEditBalance' => false,
                    'canManageProducts' => false,
                    'canVoidTransactions' => false,
                    'canManageTariffs' => false,
                    'canManageUsers' => false,
                ],
            ]);

        // Both Owner PIN (123456) and Admin Saldo PIN (654321) are accepted
        $this->withToken($this->cashierToken)->postJson('/api/v1/auth/verify-owner-pin', [
            'pin' => '999999',
        ])->assertOk()->assertJson(['valid' => false]);

        $this->withToken($this->cashierToken)->postJson('/api/v1/auth/verify-owner-pin', [
            'pin' => '123456',
        ])->assertOk()->assertJson(['valid' => true]);

        $this->withToken($this->cashierToken)->postJson('/api/v1/auth/verify-owner-pin', [
            'pin' => '654321',
        ])->assertOk()->assertJson(['valid' => true]);

        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $setor = ServiceCatalog::where('code', 'SETOR_TUNAI')->firstOrFail();

        // Cashier blocked from balance edits, product management, tariffs, and users
        $this->withToken($this->cashierToken)->postJson('/api/v1/cash-accounts', [
            'code' => 'BCA',
            'name' => 'BCA',
            'type' => 'BANK',
        ])->assertStatus(403);

        $this->withToken($this->cashierToken)->postJson("/api/v1/cash-accounts/{$laci->id}/adjust-initial", [
            'newBalance' => 5000000,
        ])->assertStatus(403);

        $this->withToken($this->cashierToken)->postJson('/api/v1/cash-accounts/transfer', [
            'fromAccountId' => $laci->id,
            'toAccountId' => $laci->id,
            'amount' => 10000,
        ])->assertStatus(403);

        $this->withToken($this->cashierToken)->postJson('/api/v1/products', [
            'name' => 'Tes Barang Kasir',
            'hpp' => 1000,
            'sellPrice' => 2000,
        ])->assertStatus(403);

        // Admin Saldo blocked from tariffs and users management (403)
        $this->withToken($this->adminSaldoToken)->postJson('/api/v1/admin-fee-tiers', [
            'serviceCatalogId' => $setor->id,
            'minAmount' => 1,
            'maxAmount' => 9999,
            'adminBank' => 500,
            'adminAgent' => 2500,
        ])->assertStatus(403);

        $this->withToken($this->adminSaldoToken)->getJson('/api/v1/users')->assertStatus(403);
        $this->withToken($this->adminSaldoToken)->getJson('/api/v1/roles')->assertStatus(403);
    }

    public function test_users_and_custom_roles_crud_lifecycle(): void
    {
        // Create custom role khusus "AUDIT_SALDO"
        $customRole = $this->withToken($this->ownerToken)->postJson('/api/v1/roles', [
            'code' => 'audit saldo',
            'name' => 'Pengelola Saldo Malam',
            'description' => 'Hanya boleh edit dan pindah saldo',
            'canEditBalance' => true,
            'canManageTariffs' => false,
            'canVoidTransactions' => false,
            'canManageProducts' => false,
            'canManageUsers' => false,
        ])->assertCreated();

        $roleId = $customRole->json('id');
        $this->assertSame('AUDIT_SALDO', $customRole->json('code'));

        // System role cannot be deleted
        $ownerRole = Role::where('code', 'OWNER')->firstOrFail();
        $this->withToken($this->ownerToken)->deleteJson("/api/v1/roles/{$ownerRole->id}")
            ->assertStatus(400);

        // Create user with custom role + PIN
        $newUser = $this->withToken($this->ownerToken)->postJson('/api/v1/users', [
            'username' => 'rina_saldo',
            'name' => 'Rina Saldo',
            'password' => 'rina1234',
            'roleId' => $roleId,
            'pin' => '778899',
        ])->assertCreated();

        $userId = $newUser->json('id');
        $this->assertTrue($newUser->json('hasPin'));
        $this->assertTrue($newUser->json('permissions.canEditBalance'));

        // Login as new user & edit QRIS balance directly
        $rinaToken = $this->postJson('/api/v1/auth/login', [
            'username' => 'rina_saldo',
            'password' => 'rina1234',
        ])->assertOk()->json('accessToken');

        $qris = CashAccount::where('code', 'QRIS')->firstOrFail();
        $this->withToken($rinaToken)->postJson("/api/v1/cash-accounts/{$qris->id}/adjust-initial", [
            'newBalance' => 750000,
            'description' => 'Set saldo oleh Rina',
        ])->assertOk()->assertJson(['balance' => 750000]);

        // Role in use cannot be deleted (400)
        $this->withToken($this->ownerToken)->deleteJson("/api/v1/roles/{$roleId}")
            ->assertStatus(400);

        // Deactivate Rina -> her existing token is immediately revoked (401)
        $cashierRole = Role::where('code', 'CASHIER')->firstOrFail();
        $this->withToken($this->ownerToken)->patchJson("/api/v1/users/{$userId}", [
            'roleId' => $cashierRole->id,
            'isActive' => false,
        ])->assertOk();

        $this->withToken($rinaToken)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Now unused custom role can be deleted
        $this->withToken($this->ownerToken)->deleteJson("/api/v1/roles/{$roleId}")
            ->assertOk()
            ->assertJson(['deleted' => true]);
    }

    public function test_admin_saldo_balance_accounts_transfer_and_operational(): void
    {
        // Admin Saldo creates new account, adjusts balance, transfers, and records operational
        $bca = $this->withToken($this->adminSaldoToken)->postJson('/api/v1/cash-accounts', [
            'code' => 'bca',
            'name' => 'BCA Toko',
            'type' => 'BANK',
            'initialBalance' => 2000000,
        ])->assertCreated();

        $bcaId = $bca->json('id');

        $this->withToken($this->adminSaldoToken)->postJson("/api/v1/cash-accounts/{$bcaId}/adjust-initial", [
            'newBalance' => 2200000,
        ])->assertOk()->assertJson(['balance' => 2200000]);

        $bni = CashAccount::where('code', 'BNI')->firstOrFail();
        $bniInit = $bni->balance;
        $this->withToken($this->adminSaldoToken)->postJson('/api/v1/cash-accounts/transfer', [
            'fromAccountId' => $bcaId,
            'toAccountId' => $bni->id,
            'amount' => 500000,
            'transferFee' => 2500,
        ])->assertOk();

        $this->assertSame(2200000 - 502500, CashAccount::findOrFail($bcaId)->balance);
        $this->assertSame($bniInit + 500000, $bni->fresh()->balance);

        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $laciBefore = $laci->balance;

        $this->withToken($this->adminSaldoToken)->postJson('/api/v1/cash-accounts/operational', [
            'cashAccountId' => $laci->id,
            'type' => 'OPERATIONAL_OUT',
            'amount' => 35000,
            'description' => 'Beli kertas thermal EDC',
        ])->assertCreated();

        $this->assertSame($laciBefore - 35000, $laci->fresh()->balance);
    }

    public function test_void_requires_pin_for_cashier_but_direct_for_admin_saldo(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $edcBri = CashAccount::where('code', 'EDC_BRI')->firstOrFail();
        $setor = ServiceCatalog::where('code', 'SETOR_TUNAI')->firstOrFail();

        $trx = $this->withToken($this->cashierToken)->postJson('/api/v1/agent-transactions', [
            'serviceCatalogId' => $setor->id,
            'sourceAccountId' => $edcBri->id,
            'paymentAccountId' => $laci->id,
            'nominal' => 100000,
        ])->assertCreated();

        // Cashier void without PIN rejected 403
        $this->withToken($this->cashierToken)
            ->postJson("/api/v1/agent-transactions/{$trx->json('id')}/void", [
                'reason' => 'Salah input kasir',
            ])->assertStatus(403);

        // Cashier void with Admin Saldo PIN (654321) succeeds
        $this->withToken($this->cashierToken)
            ->postJson("/api/v1/agent-transactions/{$trx->json('id')}/void", [
                'reason' => 'Salah input kasir disetujui Admin',
                'ownerPin' => '654321',
            ])->assertOk()->assertJson(['status' => 'VOID']);
    }

    public function test_physical_pos_lifecycle_with_admin_saldo_and_excel_export(): void
    {
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();

        // Admin Saldo creates, restocks, and opnames product
        $newProd = $this->withToken($this->adminSaldoToken)->postJson('/api/v1/products', [
            'barcode' => '899777888999',
            'name' => 'Kabel Data Type-C Fast',
            'category' => 'Aksesoris',
            'hpp' => 15000,
            'sellPrice' => 25000,
            'stock' => 5,
            'minStock' => 2,
        ])->assertCreated();
        $prodId = $newProd->json('id');

        $this->withToken($this->adminSaldoToken)->postJson("/api/v1/products/{$prodId}/restock", [
            'qty' => 5,
            'unitCost' => 16000,
        ])->assertOk()->assertJson(['stock' => 10, 'hpp' => 16000]);

        // Cashier sells item
        $sale = $this->withToken($this->cashierToken)->postJson('/api/v1/physical-sales', [
            'items' => [['productId' => $prodId, 'qty' => 2]],
            'paymentAccountId' => $laci->id,
        ])->assertCreated();
        $saleId = $sale->json('id');

        // Cashier void without PIN rejected 403
        $this->withToken($this->cashierToken)->postJson("/api/v1/physical-sales/{$saleId}/void", [
            'reason' => 'Batal beli',
        ])->assertStatus(403);

        // Admin Saldo voids directly without PIN
        $this->withToken($this->adminSaldoToken)->postJson("/api/v1/physical-sales/{$saleId}/void", [
            'reason' => 'Void oleh Admin Saldo',
        ])->assertOk()->assertJson(['status' => 'VOID']);

        $this->assertSame(10, Product::findOrFail($prodId)->stock);

        $excel = $this->withToken($this->ownerToken)->get('/api/v1/reports/export-excel')->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_check_');
        file_put_contents($tmp, $excel->getContent());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);
        $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        @unlink($tmp);
    }
}
