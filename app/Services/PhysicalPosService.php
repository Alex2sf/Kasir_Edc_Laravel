<?php

namespace App\Services;

use App\Models\AccountMutation;
use App\Models\CashAccount;
use App\Models\PhysicalSale;
use App\Models\PhysicalSaleItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PhysicalPosService
{
    public function __construct(
        private readonly LedgerService $ledgerService,
        private readonly AuthService $authService,
    ) {}

    private function generateInvoiceNo(): string
    {
        return sprintf('FSK-%s-%d', now('Asia/Jakarta')->format('YmdHis'), random_int(100, 999));
    }

    public function createSale(array $dto, User $user): PhysicalSale
    {
        $isDebt = (bool) ($dto['isDebt'] ?? false);
        $customerName = isset($dto['customerName']) ? trim((string) $dto['customerName']) : '';
        if ($isDebt && $customerName === '') {
            throw new BadRequestHttpException(
                'Nama pelanggan wajib diisi untuk penjualan Hutang / Bayar Nanti'
            );
        }

        $merged = [];
        $priceTypes = [];
        foreach ($dto['items'] as $item) {
            $pid = $item['productId'];
            $priceType = $item['priceType'] ?? 'RETAIL';
            if (($priceTypes[$pid] ?? $priceType) !== $priceType) {
                throw new BadRequestHttpException('Satu barang tidak bisa memakai harga eceran dan grosir sekaligus');
            }
            $priceTypes[$pid] = $priceType;
            $merged[$pid] = ($merged[$pid] ?? 0) + (int) $item['qty'];
        }
        ksort($merged);

        return DB::transaction(function () use ($merged, $priceTypes, $dto, $isDebt, $customerName, $user) {
            $productIds = array_keys($merged);
            $products = Product::whereIn('id', $productIds)
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($productIds as $pid) {
                if (! $products->has($pid)) {
                    throw new NotFoundHttpException("Produk {$pid} tidak ditemukan");
                }
            }

            $subtotal = 0;
            $totalHpp = 0;
            $totalProfit = 0;
            $itemRows = [];

            foreach ($merged as $pid => $qty) {
                /** @var Product $product */
                $product = $products->get($pid);
                if ($product->stock < $qty) {
                    throw new BadRequestHttpException(
                        "Stok {$product->name} tidak cukup (sisa {$product->stock}, diminta {$qty})"
                    );
                }

                $hpp = (int) $product->hpp;
                $isWholesale = $priceTypes[$pid] === 'WHOLESALE';
                if ($isWholesale && ! $product->hasWholesale()) {
                    throw new BadRequestHttpException("{$product->name} tidak punya harga grosir");
                }
                if ($isWholesale && $qty < $product->wholesale_min_qty) {
                    throw new BadRequestHttpException(
                        "Harga grosir {$product->name} minimal {$product->wholesale_min_qty} pcs (dibeli {$qty})"
                    );
                }
                $sellPrice = (int) ($isWholesale ? $product->wholesale_price : $product->sell_price);
                $lineSubtotal = $sellPrice * $qty;
                $lineHpp = $hpp * $qty;
                $lineProfit = $lineSubtotal - $lineHpp;

                $subtotal += $lineSubtotal;
                $totalHpp += $lineHpp;
                $totalProfit += $lineProfit;

                $itemRows[] = [
                    'product' => $product,
                    'qty' => $qty,
                    'hpp' => $hpp,
                    'priceType' => $priceTypes[$pid],
                    'sellPrice' => $sellPrice,
                    'lineSubtotal' => $lineSubtotal,
                    'lineProfit' => $lineProfit,
                ];
            }

            // Hanya untuk struk dan kembalian; yang masuk kas tetap sebesar subtotal.
            $paidAmount = $isDebt ? null : ($dto['paidAmount'] ?? null);
            if ($paidAmount !== null && $paidAmount < $subtotal) {
                throw new BadRequestHttpException(
                    'Uang bayar kurang Rp '.number_format($subtotal - $paidAmount, 0, ',', '.')
                );
            }

            $paymentAccountId = $dto['paymentAccountId'] ?? null;
            if (! $isDebt && ! $paymentAccountId) {
                $laci = CashAccount::where('code', 'LACI_CASH')->first();
                if (! $laci) {
                    throw new NotFoundHttpException('Akun Laci Kas tidak ditemukan');
                }
                $paymentAccountId = $laci->id;
            }

            $invoiceNo = $this->generateInvoiceNo();
            $sale = PhysicalSale::create([
                'invoice_no' => $invoiceNo,
                'payment_account_id' => $isDebt ? null : $paymentAccountId,
                'subtotal' => $subtotal,
                'paid_amount' => $paidAmount,
                'total_hpp' => $totalHpp,
                'total_profit' => $totalProfit,
                'is_debt' => $isDebt,
                'debt_paid' => ! $isDebt,
                'debt_paid_at' => $isDebt ? null : now(),
                'customer_name' => $customerName !== '' ? $customerName : null,
                'status' => 'COMPLETED',
                'notes' => ! empty($dto['notes']) ? trim((string) $dto['notes']) : null,
                'created_by' => $user->id,
                'sold_at' => now(),
            ]);

            foreach ($itemRows as $row) {
                /** @var Product $prod */
                $prod = $row['product'];
                $stockBefore = (int) $prod->stock;
                $stockAfter = $stockBefore - $row['qty'];
                $prod->update(['stock' => $stockAfter]);

                PhysicalSaleItem::create([
                    'physical_sale_id' => $sale->id,
                    'product_id' => $prod->id,
                    'product_name' => $prod->name,
                    'qty' => $row['qty'],
                    'hpp' => $row['hpp'],
                    'price_type' => $row['priceType'],
                    'sell_price' => $row['sellPrice'],
                    'subtotal' => $row['lineSubtotal'],
                    'profit' => $row['lineProfit'],
                ]);

                StockMovement::create([
                    'product_id' => $prod->id,
                    'type' => 'SALE',
                    'qty_change' => -$row['qty'],
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $row['hpp'],
                    'notes' => "Penjualan {$invoiceNo}",
                    'created_by' => $user->id,
                ]);
            }

            if (! $isDebt && $paymentAccountId) {
                $this->ledgerService->applyMutations([[
                    'cashAccountId' => $paymentAccountId,
                    'direction' => 'IN',
                    'amount' => $subtotal,
                    'mutationType' => 'PHYSICAL_SALE',
                    'referenceId' => $sale->id,
                    'description' => "Penjualan kasir fisik ({$invoiceNo})",
                    'createdBy' => $user->id,
                ]]);
            }

            return PhysicalSale::with([
                'items',
                'paymentAccount:id,code,name',
                'creator:id,username,name',
            ])->findOrFail($sale->id);
        });
    }

    public function voidSale(string $id, string $reason, User $user, ?string $ownerPin = null): PhysicalSale
    {
        if (! $user->hasPermission('can_void_transactions')) {
            $validPin = $ownerPin !== null && $ownerPin !== '' && $this->authService->verifyOwnerPin($ownerPin, 'can_void_transactions');
            if (! $validPin) {
                throw new AccessDeniedHttpException(
                    'Void penjualan memerlukan izin Admin/Owner atau PIN otorisasi yang valid'
                );
            }
        }

        return DB::transaction(function () use ($id, $reason, $user) {
            $sale = PhysicalSale::with('items')->lockForUpdate()->find($id);
            if (! $sale) {
                throw new NotFoundHttpException('Penjualan tidak ditemukan');
            }
            if ($sale->status === 'VOID') {
                throw new BadRequestHttpException('Penjualan sudah di-void sebelumnya');
            }

            $cleanReason = trim($reason);
            foreach ($sale->items as $item) {
                $product = Product::lockForUpdate()->find($item->product_id);
                if ($product) {
                    $stockBefore = (int) $product->stock;
                    $stockAfter = $stockBefore + (int) $item->qty;
                    $product->update(['stock' => $stockAfter]);

                    StockMovement::create([
                        'product_id' => $product->id,
                        'type' => 'VOID',
                        'qty_change' => (int) $item->qty,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'unit_cost' => (int) $item->hpp,
                        'notes' => "VOID {$sale->invoice_no}: {$cleanReason}",
                        'created_by' => $user->id,
                    ]);
                }
            }

            $originals = AccountMutation::where('reference_id', $sale->id)
                ->whereIn('mutation_type', ['PHYSICAL_SALE', 'DEBT_SETTLEMENT'])
                ->get();

            $reversals = [];
            foreach ($originals as $m) {
                $reversals[] = [
                    'cashAccountId' => $m->cash_account_id,
                    'direction' => $m->direction === 'IN' ? 'OUT' : 'IN',
                    'amount' => (int) $m->amount,
                    'mutationType' => 'PHYSICAL_VOID',
                    'referenceId' => $sale->id,
                    'description' => "VOID {$sale->invoice_no}: {$cleanReason}",
                    'createdBy' => $user->id,
                    'allowNegative' => true,
                ];
            }

            $this->ledgerService->applyMutations($reversals);

            $sale->update([
                'status' => 'VOID',
                'void_reason' => $cleanReason,
                'voided_at' => now(),
            ]);

            return $sale;
        });
    }

    public function settleDebt(string $id, ?string $paymentAccountId, User $user): PhysicalSale
    {
        return DB::transaction(function () use ($id, $paymentAccountId, $user) {
            $sale = PhysicalSale::lockForUpdate()->find($id);
            if (! $sale) {
                throw new NotFoundHttpException('Penjualan tidak ditemukan');
            }
            if ($sale->status !== 'COMPLETED') {
                throw new BadRequestHttpException('Penjualan sudah di-void');
            }
            if (! $sale->is_debt || $sale->debt_paid) {
                throw new BadRequestHttpException('Penjualan ini tidak memiliki hutang aktif');
            }

            $targetAccountId = $paymentAccountId;
            if (! $targetAccountId) {
                $laci = CashAccount::where('code', 'LACI_CASH')->first();
                if (! $laci) {
                    throw new NotFoundHttpException('Akun Laci Kas tidak ditemukan');
                }
                $targetAccountId = $laci->id;
            }

            $cust = $sale->customer_name ?: '-';
            $this->ledgerService->applyMutations([[
                'cashAccountId' => $targetAccountId,
                'direction' => 'IN',
                'amount' => (int) $sale->subtotal,
                'mutationType' => 'DEBT_SETTLEMENT',
                'referenceId' => $sale->id,
                'description' => "Pelunasan hutang kasir fisik {$sale->invoice_no} ({$cust})",
                'createdBy' => $user->id,
            ]]);

            $sale->update([
                'debt_paid' => true,
                'debt_paid_at' => now(),
                'payment_account_id' => $targetAccountId,
            ]);

            return $sale;
        });
    }
}
