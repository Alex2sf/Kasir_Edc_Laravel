<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\PhysicalSale;
use App\Models\PhysicalSaleItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\LedgerService;
use App\Services\PhysicalPosService;
use App\Services\ProductCsvService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PhysicalPosController
{
    public function __construct(
        private readonly PhysicalPosService $service,
        private readonly ProductCsvService $csv,
        private readonly LedgerService $ledgerService,
    ) {}

    public function listProducts(Request $request): JsonResponse
    {
        $includeInactive = $request->query('includeInactive') === 'true';
        $query = Product::query();
        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('category', 'like', $like);
            });
        }

        return response()->json($query->orderBy('name')->get());
    }

    public function listMovements(Request $request): JsonResponse
    {
        $query = StockMovement::with([
            'product:id,name,barcode,category',
            'creator:id,username,name',
        ]);

        if ($request->filled('productId')) {
            $query->where('product_id', $request->query('productId'));
        }

        return response()->json($query->orderByDesc('created_at')->limit(200)->get());
    }

    public function findByBarcode(string $barcode): JsonResponse
    {
        $clean = trim($barcode);
        $product = Product::where('barcode', $clean)->where('is_active', true)->first();
        if (! $product) {
            throw new NotFoundHttpException("Produk dengan barcode \"{$clean}\" tidak ditemukan");
        }

        return response()->json($product);
    }

    public function createProduct(Request $request): JsonResponse
    {
        $data = $request->validate([
            'barcode' => ['nullable', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:60'],
            'hpp' => ['required', 'integer', 'min:0'],
            'sellPrice' => ['required', 'integer', 'min:0'],
            'wholesalePrice' => ['nullable', 'integer', 'min:0'],
            'wholesaleMinQty' => ['nullable', 'integer', 'min:0'],
            'stock' => ['nullable', 'integer', 'min:0'],
            'minStock' => ['nullable', 'integer', 'min:0'],
        ]);

        $barcode = ! empty($data['barcode']) ? trim($data['barcode']) : null;
        if ($barcode) {
            $existing = Product::where('barcode', $barcode)->first();
            if ($existing) {
                throw new ConflictHttpException("Barcode {$barcode} sudah digunakan oleh {$existing->name}");
            }
        }

        $userId = $request->user()->id;

        $product = DB::transaction(function () use ($data, $barcode, $userId) {
            $initialStock = (int) ($data['stock'] ?? 0);
            $prod = Product::create([
                'barcode' => $barcode,
                'name' => trim($data['name']),
                'category' => ! empty($data['category']) ? trim($data['category']) : 'Umum',
                'hpp' => (int) $data['hpp'],
                'sell_price' => (int) $data['sellPrice'],
                'wholesale_price' => (int) ($data['wholesalePrice'] ?? 0),
                'wholesale_min_qty' => (int) ($data['wholesaleMinQty'] ?? 0),
                'stock' => $initialStock,
                'min_stock' => (int) ($data['minStock'] ?? 5),
                'is_active' => true,
            ]);

            if ($initialStock > 0) {
                StockMovement::create([
                    'product_id' => $prod->id,
                    'type' => 'RESTOCK',
                    'qty_change' => $initialStock,
                    'stock_before' => 0,
                    'stock_after' => $initialStock,
                    'unit_cost' => (int) $data['hpp'],
                    'notes' => 'Stok awal produk baru',
                    'created_by' => $userId,
                ]);
            }

            return $prod;
        });

        return response()->json($product, 201);
    }

    public function updateProduct(Request $request, string $id): JsonResponse
    {
        $product = Product::find($id);
        if (! $product) {
            throw new NotFoundHttpException('Produk tidak ditemukan');
        }

        $data = $request->validate([
            'barcode' => ['nullable', 'string', 'max:64'],
            'name' => ['sometimes', 'string', 'max:150'],
            'category' => ['sometimes', 'string', 'max:60'],
            'hpp' => ['sometimes', 'integer', 'min:0'],
            'sellPrice' => ['sometimes', 'integer', 'min:0'],
            'wholesalePrice' => ['sometimes', 'integer', 'min:0'],
            'wholesaleMinQty' => ['sometimes', 'integer', 'min:0'],
            'minStock' => ['sometimes', 'integer', 'min:0'],
            'isActive' => ['sometimes', 'boolean'],
        ]);

        $updates = [];
        if (array_key_exists('barcode', $data)) {
            $barcode = $data['barcode'] !== null && trim($data['barcode']) !== '' ? trim($data['barcode']) : null;
            if ($barcode && $barcode !== $product->barcode) {
                $existing = Product::where('barcode', $barcode)->where('id', '!=', $id)->first();
                if ($existing) {
                    throw new ConflictHttpException("Barcode {$barcode} sudah digunakan oleh {$existing->name}");
                }
            }
            $updates['barcode'] = $barcode;
        }
        if (array_key_exists('name', $data)) {
            $updates['name'] = trim($data['name']);
        }
        if (array_key_exists('category', $data)) {
            $updates['category'] = trim($data['category']) ?: 'Umum';
        }
        if (array_key_exists('hpp', $data)) {
            $updates['hpp'] = (int) $data['hpp'];
        }
        if (array_key_exists('sellPrice', $data)) {
            $updates['sell_price'] = (int) $data['sellPrice'];
        }
        if (array_key_exists('wholesalePrice', $data)) {
            $updates['wholesale_price'] = (int) $data['wholesalePrice'];
        }
        if (array_key_exists('wholesaleMinQty', $data)) {
            $updates['wholesale_min_qty'] = (int) $data['wholesaleMinQty'];
        }
        if (array_key_exists('minStock', $data)) {
            $updates['min_stock'] = (int) $data['minStock'];
        }
        if (array_key_exists('isActive', $data)) {
            $updates['is_active'] = (bool) $data['isActive'];
        }

        $product->update($updates);

        return response()->json($product);
    }

    public function deleteProduct(string $id): JsonResponse
    {
        $product = Product::find($id);
        if (! $product) {
            throw new NotFoundHttpException('Produk tidak ditemukan');
        }

        // Produk yang pernah terjual dipertahankan (riwayat nota & laba) dan hanya disembunyikan.
        if (PhysicalSaleItem::where('product_id', $id)->exists()) {
            $product->update(['is_active' => false]);

            return response()->json([
                'deleted' => false,
                'archived' => true,
                'message' => "{$product->name} punya riwayat penjualan, jadi diarsipkan (tidak tampil di kasir) dan tidak dihapus permanen.",
            ]);
        }

        $name = $product->name;
        $product->delete();

        return response()->json([
            'deleted' => true,
            'archived' => false,
            'message' => "{$name} dihapus permanen.",
        ]);
    }

    public function productTemplate(): Response
    {
        return $this->csvResponse($this->csv->template(), 'template-data-barang.csv');
    }

    public function exportProducts(): Response
    {
        return $this->csvResponse(
            $this->csv->export(),
            'data-barang-'.now('Asia/Jakarta')->format('Ymd-His').'.csv'
        );
    }

    public function importProducts(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
        ]);

        $result = $this->csv->import(
            (string) file_get_contents($request->file('file')->getRealPath()),
            $request->user()
        );

        return response()->json($result);
    }

    private function csvResponse(string $csv, string $filename): Response
    {
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function restock(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'qty' => ['required', 'integer', 'min:1'],
            'unitCost' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $userId = $request->user()->id;

        $product = DB::transaction(function () use ($id, $data, $userId) {
            $prod = Product::lockForUpdate()->find($id);
            if (! $prod) {
                throw new NotFoundHttpException('Produk tidak ditemukan');
            }

            $stockBefore = (int) $prod->stock;
            $qty = (int) $data['qty'];
            $stockAfter = $stockBefore + $qty;
            $nextHpp = array_key_exists('unitCost', $data) && $data['unitCost'] !== null
                ? (int) $data['unitCost']
                : (int) $prod->hpp;

            $prod->update([
                'stock' => $stockAfter,
                'hpp' => $nextHpp,
            ]);

            StockMovement::create([
                'product_id' => $prod->id,
                'type' => 'RESTOCK',
                'qty_change' => $qty,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'unit_cost' => $nextHpp,
                'notes' => ! empty($data['notes']) ? trim($data['notes']) : 'Tambah stok',
                'created_by' => $userId,
            ]);

            return $prod;
        });

        return response()->json($product);
    }

    /** Belanja stok banyak barang sekaligus: stok bertambah dan harga diperbarui, semua atau tidak sama sekali. */
    public function restockBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cashAccountId' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.productId' => ['required', 'uuid', 'distinct'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.hpp' => ['required', 'integer', 'min:0'],
            'items.*.sellPrice' => ['required', 'integer', 'min:0'],
            'items.*.wholesalePrice' => ['required', 'integer', 'min:0'],
            'items.*.wholesaleMinQty' => ['required', 'integer', 'min:0'],
        ]);

        $userId = $request->user()->id;

        DB::transaction(function () use ($data, $userId) {
            $total = 0;
            foreach ($data['items'] as $item) {
                $prod = Product::lockForUpdate()->find($item['productId']);
                if (! $prod) {
                    throw new NotFoundHttpException('Produk tidak ditemukan');
                }

                $stockBefore = (int) $prod->stock;
                $stockAfter = $stockBefore + (int) $item['qty'];

                $prod->update([
                    'stock' => $stockAfter,
                    'hpp' => (int) $item['hpp'],
                    'sell_price' => (int) $item['sellPrice'],
                    'wholesale_price' => (int) $item['wholesalePrice'],
                    'wholesale_min_qty' => (int) $item['wholesaleMinQty'],
                ]);

                StockMovement::create([
                    'product_id' => $prod->id,
                    'type' => 'RESTOCK',
                    'qty_change' => (int) $item['qty'],
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => (int) $item['hpp'],
                    'notes' => 'Belanja stok',
                    'created_by' => $userId,
                ]);

                $total += (int) $item['qty'] * (int) $item['hpp'];
            }

            // Belanja toko: kas berkurang, profit tetap. Saldo kurang = stok juga batal tersimpan.
            $this->ledgerService->applyMutations([[
                'cashAccountId' => $data['cashAccountId'],
                'direction' => 'OUT',
                'amount' => $total,
                'mutationType' => 'OPERATIONAL_OUT',
                'description' => 'Belanja stok '.count($data['items']).' barang',
                'createdBy' => $userId,
            ]]);
        });

        return response()->json(['updated' => count($data['items'])]);
    }

    public function opname(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'actualStock' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $userId = $request->user()->id;

        $product = DB::transaction(function () use ($id, $data, $userId) {
            $prod = Product::lockForUpdate()->find($id);
            if (! $prod) {
                throw new NotFoundHttpException('Produk tidak ditemukan');
            }

            $stockBefore = (int) $prod->stock;
            $actual = (int) $data['actualStock'];
            $qtyChange = $actual - $stockBefore;

            $prod->update(['stock' => $actual]);

            StockMovement::create([
                'product_id' => $prod->id,
                'type' => 'OPNAME',
                'qty_change' => $qtyChange,
                'stock_before' => $stockBefore,
                'stock_after' => $actual,
                'unit_cost' => (int) $prod->hpp,
                'notes' => ! empty($data['notes']) ? trim($data['notes']) : 'Stock opname',
                'created_by' => $userId,
            ]);

            return $prod;
        });

        return response()->json($product);
    }

    public function listSales(Request $request): JsonResponse
    {
        $query = PhysicalSale::with([
            'items',
            'paymentAccount:id,code,name',
            'creator:id,username,name',
        ]);

        if ($request->query('debtOnly') === 'true') {
            $query->where('is_debt', true)->where('debt_paid', false)->where('status', 'COMPLETED');
        }
        if ($request->filled('from')) {
            $from = Carbon::parse($request->query('from'), 'Asia/Jakarta')->startOfDay();
            $query->where('sold_at', '>=', $from);
        }
        if ($request->filled('to')) {
            $to = Carbon::parse($request->query('to'), 'Asia/Jakarta')->endOfDay();
            $query->where('sold_at', '<=', $to);
        }

        return response()->json($query->orderByDesc('sold_at')->limit(200)->get());
    }

    public function createSale(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.productId' => ['required', 'uuid'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.priceType' => ['nullable', 'in:RETAIL,WHOLESALE'],
            'paidAmount' => ['nullable', 'integer', 'min:0'],
            'paymentAccountId' => ['nullable', 'uuid'],
            'isDebt' => ['nullable', 'boolean'],
            'customerName' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'],
        ]);

        return response()->json($this->service->createSale($data, $request->user()), 201);
    }

    public function voidSale(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string'],
            'ownerPin' => ['nullable', 'string'],
        ]);

        return response()->json(
            $this->service->voidSale($id, $data['reason'], $request->user(), $data['ownerPin'] ?? null)
        );
    }

    public function settleDebt(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'paymentAccountId' => ['nullable', 'uuid'],
        ]);

        return response()->json(
            $this->service->settleDebt($id, $data['paymentAccountId'] ?? null, $request->user())
        );
    }
}
