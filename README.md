# SHANTI BASRI CELL - Laravel API Backend (`edckasir`)

REST API Backend untuk sistem kasir BRILink & Konter **Shanti Basri Cell** dengan tabel `roles` & `users` (RBAC).

## Stack
- PHP 8.3 (Laragon) + Laravel
- MySQL 8.0 (`DB_DATABASE=edckasir`, test `edckasir_test`)
- Bearer Token Auth (`api_tokens` SHA-256 + `ApiTokenAuth` & `PermissionMiddleware`)
- Atomic Double-Entry Ledger (`DB::transaction` + `lockForUpdate()`)
- Native OpenXML Multi-Sheet `.xlsx` Export (`SimpleXlsxWriter` via `ZipArchive`)

## Role & Permission Columns (`roles`)
- `can_edit_balance`: Set/edit saldo akun, tambah akun kas, pindah saldo, operasional
- `can_manage_products`: Tambah/edit produk, restock, stock opname
- `can_void_transactions`: Void transaksi agen & kasir fisik tanpa PIN
- `can_manage_tariffs`: Kelola tier tarif admin
- `can_manage_users`: CRUD user & matriks role (`/api/v1/users`, `/api/v1/roles`)
