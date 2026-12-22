<?php

namespace Database\Seeders;

use App\Models\AccountMutation;
use App\Models\AdminFeeTier;
use App\Models\CashAccount;
use App\Models\Product;
use App\Models\Role;
use App\Models\ServiceCatalog;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $ownerRole = Role::updateOrCreate(
            ['code' => 'OWNER'],
            [
                'name' => 'Owner / Pemilik',
                'description' => 'Akses penuh seluruh laporan, saldo, tarif, produk, dan manajemen user.',
                'is_system' => true,
                'can_edit_balance' => true,
                'can_manage_tariffs' => true,
                'can_void_transactions' => true,
                'can_manage_products' => true,
                'can_manage_users' => true,
            ]
        );

        $adminSaldoRole = Role::updateOrCreate(
            ['code' => 'ADMIN_SALDO'],
            [
                'name' => 'Admin Saldo & Stok',
                'description' => 'Khusus mengelola penyesuaian saldo akun, stok/opname barang, dan void transaksi.',
                'is_system' => true,
                'can_edit_balance' => true,
                'can_manage_tariffs' => false,
                'can_void_transactions' => true,
                'can_manage_products' => true,
                'can_manage_users' => false,
            ]
        );

        $cashierRole = Role::updateOrCreate(
            ['code' => 'CASHIER'],
            [
                'name' => 'Kasir Operasional',
                'description' => 'Murni melayani transaksi agen & kasir fisik. Diskon tarif & void wajib PIN otorisasi.',
                'is_system' => true,
                'can_edit_balance' => false,
                'can_manage_tariffs' => false,
                'can_void_transactions' => false,
                'can_manage_products' => false,
                'can_manage_users' => false,
            ]
        );

        $owner = User::firstOrCreate(
            ['username' => 'owner'],
            [
                'name' => 'Shanti Purnama Sari',
                'password_hash' => Hash::make('owner123'),
                'role' => 'OWNER',
                'role_id' => $ownerRole->id,
                'owner_pin_hash' => Hash::make('123456'),
                'is_active' => true,
            ]
        );
        if (! $owner->role_id) {
            $owner->update(['role_id' => $ownerRole->id, 'role' => 'OWNER']);
        }

        $adminSaldo = User::firstOrCreate(
            ['username' => 'admin'],
            [
                'name' => 'Admin Pengelola Saldo',
                'password_hash' => Hash::make('admin123'),
                'role' => 'ADMIN_SALDO',
                'role_id' => $adminSaldoRole->id,
                'owner_pin_hash' => Hash::make('654321'),
                'is_active' => true,
            ]
        );
        if (! $adminSaldo->role_id) {
            $adminSaldo->update(['role_id' => $adminSaldoRole->id, 'role' => 'ADMIN_SALDO']);
        }

        $kasir = User::firstOrCreate(
            ['username' => 'kasir'],
            [
                'name' => 'Kasir Shift 1',
                'password_hash' => Hash::make('kasir123'),
                'role' => 'CASHIER',
                'role_id' => $cashierRole->id,
                'owner_pin_hash' => null,
                'is_active' => true,
            ]
        );
        if (! $kasir->role_id) {
            $kasir->update(['role_id' => $cashierRole->id, 'role' => 'CASHIER']);
        }

        $accountsData = [
            ['code' => 'LACI_CASH', 'name' => 'Laci Kas', 'type' => 'CASH', 'balance' => 3500000, 'sort_order' => 1],
            ['code' => 'EDC_BRI', 'name' => 'EDC BRI', 'type' => 'BANK', 'balance' => 11500000, 'sort_order' => 2],
            ['code' => 'BRI', 'name' => 'BRI', 'type' => 'BANK', 'balance' => 5000000, 'sort_order' => 3],
            ['code' => 'BNI', 'name' => 'BNI', 'type' => 'BANK', 'balance' => 1000000, 'sort_order' => 4],
            ['code' => 'BSB_SUMSEL', 'name' => 'BSB Sumsel', 'type' => 'BANK', 'balance' => 500000, 'sort_order' => 5],
            ['code' => 'MANDIRI', 'name' => 'Mandiri', 'type' => 'BANK', 'balance' => 1000000, 'sort_order' => 6],
            ['code' => 'SEABANK', 'name' => 'SeaBank', 'type' => 'BANK', 'balance' => 2500000, 'sort_order' => 7],
            ['code' => 'DANA', 'name' => 'DANA', 'type' => 'EWALLET', 'balance' => 500000, 'sort_order' => 8],
            ['code' => 'QRIS', 'name' => 'QRIS', 'type' => 'BANK', 'balance' => 0, 'sort_order' => 9],
            ['code' => 'DIGIPOS', 'name' => 'Digipos', 'type' => 'PROVIDER', 'balance' => 1000000, 'sort_order' => 10],
            ['code' => 'GOBUY', 'name' => 'GoBuy', 'type' => 'PROVIDER', 'balance' => 1500000, 'sort_order' => 11],
            ['code' => 'KAI', 'name' => 'KAI', 'type' => 'PROVIDER', 'balance' => 500000, 'sort_order' => 12],
            ['code' => 'SYDIVA', 'name' => 'Sydiva', 'type' => 'PROVIDER', 'balance' => 500000, 'sort_order' => 13],
        ];

        foreach ($accountsData as $item) {
            $existing = CashAccount::where('code', $item['code'])->first();
            if (! $existing) {
                $acc = CashAccount::create([
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'type' => $item['type'],
                    'balance' => $item['balance'],
                    'is_active' => true,
                    'sort_order' => $item['sort_order'],
                ]);

                if ($item['balance'] > 0) {
                    AccountMutation::create([
                        'cash_account_id' => $acc->id,
                        'direction' => 'IN',
                        'amount' => $item['balance'],
                        'balance_before' => 0,
                        'balance_after' => $item['balance'],
                        'mutation_type' => 'INITIAL_BALANCE',
                        'description' => "Saldo awal {$item['name']}",
                        'created_by' => $owner->id,
                        'mutated_at' => now(),
                    ]);
                }
            }
        }

        $standardTiers = [
            ['min_amount' => 10000, 'max_amount' => 500000, 'admin_bank' => 1000, 'admin_agent' => 4000],
            ['min_amount' => 500001, 'max_amount' => 1000000, 'admin_bank' => 1000, 'admin_agent' => 6000],
            ['min_amount' => 1000001, 'max_amount' => 3000000, 'admin_bank' => 1500, 'admin_agent' => 8500],
            ['min_amount' => 3000001, 'max_amount' => 5000000, 'admin_bank' => 2000, 'admin_agent' => 13000],
            ['min_amount' => 5000001, 'max_amount' => 50000000, 'admin_bank' => 3000, 'admin_agent' => 17000],
        ];

        $catalogsData = [
            ['code' => 'SETOR_TUNAI', 'name' => 'Setor Tunai', 'category' => 'TRANSFER_SETOR', 'default_admin_bank' => 1000, 'default_admin_agent' => 4000, 'sort_order' => 1, 'with_tiers' => true],
            ['code' => 'TRANSFER_BANK', 'name' => 'Transfer Antar Bank', 'category' => 'TRANSFER_SETOR', 'default_admin_bank' => 1000, 'default_admin_agent' => 4000, 'sort_order' => 2, 'with_tiers' => true],
            ['code' => 'TARIK_TUNAI', 'name' => 'Tarik Tunai', 'category' => 'TARIK_TUNAI', 'default_admin_bank' => 1000, 'default_admin_agent' => 4000, 'sort_order' => 3, 'with_tiers' => true],
            ['code' => 'PULSA', 'name' => 'Pulsa Reguler', 'category' => 'PPOB', 'default_admin_bank' => 0, 'default_admin_agent' => 2000, 'sort_order' => 4, 'with_tiers' => false],
            ['code' => 'PAKET_DATA', 'name' => 'Paket Internet', 'category' => 'PPOB', 'default_admin_bank' => 0, 'default_admin_agent' => 3000, 'sort_order' => 5, 'with_tiers' => false],
            ['code' => 'TOKEN_LISTRIK', 'name' => 'Token Listrik / PLN', 'category' => 'PPOB', 'default_admin_bank' => 500, 'default_admin_agent' => 2500, 'sort_order' => 6, 'with_tiers' => false],
            ['code' => 'PDAM', 'name' => 'Tagihan PDAM', 'category' => 'PPOB', 'default_admin_bank' => 500, 'default_admin_agent' => 2500, 'sort_order' => 7, 'with_tiers' => false],
            ['code' => 'BPJS', 'name' => 'Tagihan BPJS', 'category' => 'PPOB', 'default_admin_bank' => 500, 'default_admin_agent' => 2500, 'sort_order' => 8, 'with_tiers' => false],
            ['code' => 'TOPUP_EWALLET', 'name' => 'Top Up E-Wallet (DANA/OVO/GoPay)', 'category' => 'TRANSFER_SETOR', 'default_admin_bank' => 500, 'default_admin_agent' => 2500, 'sort_order' => 9, 'with_tiers' => true],
        ];

        foreach ($catalogsData as $c) {
            $catalog = ServiceCatalog::firstOrCreate(
                ['code' => $c['code']],
                [
                    'name' => $c['name'],
                    'category' => $c['category'],
                    'default_admin_bank' => $c['default_admin_bank'],
                    'default_admin_agent' => $c['default_admin_agent'],
                    'is_active' => true,
                    'sort_order' => $c['sort_order'],
                ]
            );

            if ($c['with_tiers'] && AdminFeeTier::where('service_catalog_id', $catalog->id)->count() === 0) {
                foreach ($standardTiers as $t) {
                    AdminFeeTier::create([
                        'service_catalog_id' => $catalog->id,
                        'min_amount' => $t['min_amount'],
                        'max_amount' => $t['max_amount'],
                        'admin_bank' => $t['admin_bank'],
                        'admin_agent' => $t['admin_agent'],
                        'is_active' => true,
                    ]);
                }
            }
        }

        $productsData = [
            ['barcode' => '8991001000011', 'name' => 'Kartu Perdana Telkomsel 3GB', 'category' => 'Kartu Perdana', 'hpp' => 18000, 'sell_price' => 25000, 'stock' => 25, 'min_stock' => 5],
            ['barcode' => '8991001000028', 'name' => 'Surya 12 Batang', 'category' => 'Rokok', 'hpp' => 23500, 'sell_price' => 26000, 'stock' => 30, 'min_stock' => 6],
            ['barcode' => '8991001000035', 'name' => 'Esse Change', 'category' => 'Rokok', 'hpp' => 33000, 'sell_price' => 36000, 'stock' => 20, 'min_stock' => 5],
            ['barcode' => '8991001000042', 'name' => 'Korek Api Tokai', 'category' => 'Aksesoris', 'hpp' => 2500, 'sell_price' => 4000, 'stock' => 40, 'min_stock' => 10],
            ['barcode' => '8991001000059', 'name' => 'FreshCare Roll On 10ml', 'category' => 'Obat & Kesehatan', 'hpp' => 12000, 'sell_price' => 15000, 'stock' => 15, 'min_stock' => 4],
            ['barcode' => '8991001000066', 'name' => 'Penghapus Joyko Kecil', 'category' => 'ATK', 'hpp' => 1500, 'sell_price' => 3000, 'stock' => 35, 'min_stock' => 10],
            ['barcode' => '8991001000073', 'name' => 'Parfum Refill 30ml', 'category' => 'Parfum', 'hpp' => 20000, 'sell_price' => 35000, 'stock' => 12, 'min_stock' => 3],
        ];

        foreach ($productsData as $p) {
            $existing = Product::where('barcode', $p['barcode'])->first();
            if (! $existing) {
                $prod = Product::create(array_merge($p, ['is_active' => true]));
                if ($p['stock'] > 0) {
                    StockMovement::create([
                        'product_id' => $prod->id,
                        'type' => 'RESTOCK',
                        'qty_change' => $p['stock'],
                        'stock_before' => 0,
                        'stock_after' => $p['stock'],
                        'unit_cost' => $p['hpp'],
                        'notes' => 'Stok awal seed',
                        'created_by' => $owner->id,
                    ]);
                }
            }
        }
    }
}
