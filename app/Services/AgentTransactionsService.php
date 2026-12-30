<?php

namespace App\Services;

use App\Models\AccountMutation;
use App\Models\AgentTransaction;
use App\Models\CashAccount;
use App\Models\ServiceCatalog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AgentTransactionsService
{
    public function __construct(
        private readonly AdminFeesService $adminFeesService,
        private readonly AuthService $authService,
        private readonly LedgerService $ledgerService,
    ) {}

    private function generateInvoiceNo(): string
    {
        return sprintf('AGN-%s-%d', now('Asia/Jakarta')->format('YmdHis'), random_int(100, 999));
    }

    public function create(array $dto, User $user): AgentTransaction
    {
        $catalog = ServiceCatalog::find($dto['serviceCatalogId']);
        if (! $catalog || ! $catalog->is_active) {
            throw new NotFoundHttpException('Layanan tidak ditemukan');
        }

        if ($catalog->category === 'FEE') {
            return $this->createFee($catalog, $dto, $user);
        }
        if (empty($dto['sourceAccountId'])) {
            throw new BadRequestHttpException('Akun sumber wajib dipilih');
        }

        $nominal = (int) $dto['nominal'];
        $tierCalc = $this->adminFeesService->calculate($catalog->id, $nominal);

        $isTarik = $catalog->category === 'TARIK_TUNAI';
        $isPpob = $catalog->category === 'PPOB';
        // Hanya Setor/Transfer/Top Up E-Wallet yang memakai potongan admin bank.
        $usesBankAdmin = ! $isTarik && ! $isPpob;

        if (! $usesBankAdmin) {
            $tierCalc['adminBank'] = 0;
        }

        $adminBank = $usesBankAdmin && array_key_exists('adminBank', $dto) && $dto['adminBank'] !== null
            ? (int) $dto['adminBank']
            : $tierCalc['adminBank'];
        $adminAgent = array_key_exists('adminAgent', $dto) && $dto['adminAgent'] !== null
            ? (int) $dto['adminAgent']
            : $tierCalc['adminAgent'];

        // PPOB: nominal = modal, adminAgent = total bayar - modal; harga bebas, bukan tarif tetap.
        $isCustomFee = ! $isPpob
            && ($adminBank !== $tierCalc['adminBank'] || $adminAgent !== $tierCalc['adminAgent']);

        if ($isCustomFee && ! $user->hasPermission('can_manage_tariffs') && ! $user->hasPermission('can_edit_balance')) {
            $pin = (string) ($dto['ownerPin'] ?? '');
            $validPin = $pin !== '' && $this->authService->verifyOwnerPin($pin);
            if (! $validPin) {
                throw new AccessDeniedHttpException(
                    'Perubahan tarif admin manual hanya boleh dilakukan oleh Owner/Admin atau dengan PIN otorisasi yang valid'
                );
            }
        }

        $isDebt = (bool) ($dto['isDebt'] ?? false);
        $customerName = isset($dto['customerName']) ? trim((string) $dto['customerName']) : '';
        if ($isDebt && $customerName === '') {
            throw new BadRequestHttpException(
                'Nama pelanggan wajib diisi untuk transaksi Hutang / Bayar Nanti'
            );
        }

        // Biaya yang ditagih ke pelanggan hanyalah admin agen; admin bank (jika ada) ditanggung agen.
        $grossFee = $adminAgent;
        $withdrawFeeMode = $isTarik
            ? ($dto['withdrawFeeMode'] ?? 'DEDUCT_FROM_CASH')
            : null;

        if ($isTarik) {
            $netProfit = $adminAgent;
            $customerTotal = $withdrawFeeMode === 'DEDUCT_FROM_CASH'
                ? max(0, $nominal - $grossFee)
                : $nominal;
        } else {
            // Admin bank ditanggung agen (dipotong dari profit), bukan ditambahkan ke tagihan pelanggan.
            $netProfit = $adminAgent - $adminBank;
            $customerTotal = $nominal + $adminAgent;
        }

        $cashPending = $isTarik && (bool) ($dto['cashPending'] ?? false);
        if ($cashPending && $customerName === '') {
            throw new BadRequestHttpException('Nama pelanggan wajib diisi jika cash belum diambil');
        }

        return DB::transaction(function () use (
            $cashPending,
            $dto,
            $catalog,
            $nominal,
            $adminBank,
            $adminAgent,
            $grossFee,
            $netProfit,
            $customerTotal,
            $withdrawFeeMode,
            $isCustomFee,
            $isDebt,
            $customerName,
            $user
        ) {
            $paymentAccountId = $dto['paymentAccountId'] ?? null;
            if (! $paymentAccountId) {
                $laci = CashAccount::where('code', 'LACI_CASH')->first();
                if (! $laci) {
                    throw new NotFoundHttpException('Akun Laci Kas default tidak ditemukan');
                }
                $paymentAccountId = $laci->id;
            }

            $invoiceNo = $this->generateInvoiceNo();
            $txRecord = AgentTransaction::create([
                'invoice_no' => $invoiceNo,
                'service_catalog_id' => $catalog->id,
                'service_category' => $catalog->category,
                'source_account_id' => $dto['sourceAccountId'],
                'payment_account_id' => ($isDebt && $catalog->category !== 'TARIK_TUNAI') ? null : $paymentAccountId,
                'nominal' => $nominal,
                'admin_bank' => $adminBank,
                'admin_agent' => $adminAgent,
                'gross_fee' => $grossFee,
                'net_profit' => $netProfit,
                'customer_total' => $customerTotal,
                'withdraw_fee_mode' => $withdrawFeeMode,
                'is_custom_fee' => $isCustomFee,
                'is_debt' => $isDebt,
                'debt_paid' => ! $isDebt,
                'debt_paid_at' => $isDebt ? null : now(),
                'customer_name' => $customerName !== '' ? $customerName : null,
                'reference_no' => ! empty($dto['referenceNo']) ? trim((string) $dto['referenceNo']) : null,
                'notes' => ! empty($dto['notes']) ? trim((string) $dto['notes']) : null,
                'cash_pending' => $cashPending,
                'status' => 'COMPLETED',
                'created_by' => $user->id,
                'transacted_at' => now(),
            ]);

            $mutations = [];

            if ($catalog->category === 'TARIK_TUNAI') {
                $mutations[] = [
                    'cashAccountId' => $dto['sourceAccountId'],
                    'direction' => 'IN',
                    'amount' => $nominal - $adminBank,
                    'mutationType' => 'AGENT_TRX',
                    'referenceId' => $txRecord->id,
                    'description' => "{$catalog->name} ({$invoiceNo})",
                    'createdBy' => $user->id,
                ];

                $cashOutAmount = $isDebt ? $nominal : ($nominal - $grossFee);
                // Cash belum diambil: uang baru keluar dari laci saat handOverCash().
                if ($cashOutAmount > 0 && ! $cashPending) {
                    $suffix = $isDebt ? ' [Hutang Admin]' : '';
                    $mutations[] = [
                        'cashAccountId' => $paymentAccountId,
                        'direction' => 'OUT',
                        'amount' => $cashOutAmount,
                        'mutationType' => 'AGENT_TRX',
                        'referenceId' => $txRecord->id,
                        'description' => "{$catalog->name} ({$invoiceNo}){$suffix}",
                        'createdBy' => $user->id,
                    ];
                }
            } else {
                $mutations[] = [
                    'cashAccountId' => $dto['sourceAccountId'],
                    'direction' => 'OUT',
                    'amount' => $nominal + $adminBank,
                    'mutationType' => 'AGENT_TRX',
                    'referenceId' => $txRecord->id,
                    'description' => "{$catalog->name} ({$invoiceNo})",
                    'createdBy' => $user->id,
                ];

                if (! $isDebt) {
                    $mutations[] = [
                        'cashAccountId' => $paymentAccountId,
                        'direction' => 'IN',
                        'amount' => $customerTotal,
                        'mutationType' => 'AGENT_TRX',
                        'referenceId' => $txRecord->id,
                        'description' => "Pembayaran {$catalog->name} ({$invoiceNo})",
                        'createdBy' => $user->id,
                    ];
                }
            }

            $this->ledgerService->applyMutations($mutations);

            return AgentTransaction::with([
                'serviceCatalog:id,code,name,category',
                'sourceAccount:id,code,name,type',
                'paymentAccount:id,code,name,type',
                'creator:id,username,name',
            ])->findOrFail($txRecord->id);
        });
    }

    // Fee BRILink / Jasa Transfer: uang masuk seluruhnya profit, bukan omzet (nominal 0).
    private function createFee(ServiceCatalog $catalog, array $dto, User $user): AgentTransaction
    {
        $fee = (int) $dto['nominal'];

        return DB::transaction(function () use ($catalog, $dto, $fee, $user) {
            $paymentAccountId = $dto['paymentAccountId']
                ?? CashAccount::where('code', 'LACI_CASH')->value('id');
            if (! $paymentAccountId) {
                throw new NotFoundHttpException('Akun Laci Kas default tidak ditemukan');
            }

            $invoiceNo = $this->generateInvoiceNo();
            $notes = trim((string) ($dto['notes'] ?? ''));
            $trx = AgentTransaction::create([
                'invoice_no' => $invoiceNo,
                'service_catalog_id' => $catalog->id,
                'service_category' => $catalog->category,
                'source_account_id' => null,
                'payment_account_id' => $paymentAccountId,
                'nominal' => 0,
                'admin_bank' => 0,
                'admin_agent' => $fee,
                'gross_fee' => $fee,
                'net_profit' => $fee,
                'customer_total' => $fee,
                'is_debt' => false,
                'debt_paid' => true,
                'debt_paid_at' => now(),
                'notes' => $notes !== '' ? $notes : null,
                'status' => 'COMPLETED',
                'created_by' => $user->id,
                'transacted_at' => now(),
            ]);

            $this->ledgerService->applyMutations([[
                'cashAccountId' => $paymentAccountId,
                'direction' => 'IN',
                'amount' => $fee,
                'mutationType' => 'AGENT_TRX',
                'referenceId' => $trx->id,
                'description' => "{$catalog->name} ({$invoiceNo})",
                'createdBy' => $user->id,
            ]]);

            return AgentTransaction::with([
                'serviceCatalog:id,code,name,category',
                'sourceAccount:id,code,name,type',
                'paymentAccount:id,code,name,type',
                'creator:id,username,name',
            ])->findOrFail($trx->id);
        });
    }

    public function voidTransaction(string $id, string $reason, User $user, ?string $ownerPin = null): AgentTransaction
    {
        if (! $user->hasPermission('can_void_transactions')) {
            $validPin = $ownerPin !== null && $ownerPin !== '' && $this->authService->verifyOwnerPin($ownerPin, 'can_void_transactions');
            if (! $validPin) {
                throw new AccessDeniedHttpException(
                    'Void transaksi memerlukan izin Admin/Owner atau PIN otorisasi yang valid'
                );
            }
        }

        return DB::transaction(function () use ($id, $reason, $user) {
            $trx = AgentTransaction::lockForUpdate()->find($id);
            if (! $trx) {
                throw new NotFoundHttpException('Transaksi tidak ditemukan');
            }
            if ($trx->status === 'VOID') {
                throw new BadRequestHttpException('Transaksi sudah di-void sebelumnya');
            }

            $originals = AccountMutation::where('reference_id', $trx->id)
                ->whereIn('mutation_type', ['AGENT_TRX', 'DEBT_SETTLEMENT'])
                ->get();

            $reversals = [];
            $cleanReason = trim($reason);
            foreach ($originals as $m) {
                $reversals[] = [
                    'cashAccountId' => $m->cash_account_id,
                    'direction' => $m->direction === 'IN' ? 'OUT' : 'IN',
                    'amount' => (int) $m->amount,
                    'mutationType' => 'AGENT_VOID',
                    'referenceId' => $trx->id,
                    'description' => "VOID {$trx->invoice_no}: {$cleanReason}",
                    'createdBy' => $user->id,
                    'allowNegative' => true,
                ];
            }

            $this->ledgerService->applyMutations($reversals);

            $trx->update([
                'status' => 'VOID',
                'void_reason' => $cleanReason,
                'voided_at' => now(),
            ]);

            return $trx;
        });
    }

    public function handOverCash(string $id, User $user): AgentTransaction
    {
        return DB::transaction(function () use ($id, $user) {
            $trx = AgentTransaction::lockForUpdate()->find($id);
            if (! $trx) {
                throw new NotFoundHttpException('Transaksi tidak ditemukan');
            }
            if ($trx->status !== 'COMPLETED') {
                throw new BadRequestHttpException('Transaksi sudah di-void');
            }
            if (! $trx->cash_pending) {
                throw new BadRequestHttpException('Cash transaksi ini sudah diambil');
            }

            $amount = (int) $trx->nominal - ($trx->is_debt ? 0 : (int) $trx->gross_fee);
            if ($amount > 0) {
                $cust = $trx->customer_name ?: '-';
                $this->ledgerService->applyMutations([[
                    'cashAccountId' => $trx->payment_account_id,
                    'direction' => 'OUT',
                    'amount' => $amount,
                    'mutationType' => 'AGENT_TRX',
                    'referenceId' => $trx->id,
                    'description' => "Cash diambil {$trx->invoice_no} ({$cust})",
                    'createdBy' => $user->id,
                ]]);
            }

            $trx->update(['cash_pending' => false, 'cash_taken_at' => now()]);

            return $trx;
        });
    }

    public function settleDebt(string $id, ?string $paymentAccountId, User $user): AgentTransaction
    {
        return DB::transaction(function () use ($id, $paymentAccountId, $user) {
            $trx = AgentTransaction::lockForUpdate()->find($id);
            if (! $trx) {
                throw new NotFoundHttpException('Transaksi tidak ditemukan');
            }
            if ($trx->status !== 'COMPLETED') {
                throw new BadRequestHttpException('Transaksi sudah di-void');
            }
            if (! $trx->is_debt || $trx->debt_paid) {
                throw new BadRequestHttpException('Transaksi ini tidak memiliki hutang aktif');
            }

            $targetAccountId = $paymentAccountId;
            if (! $targetAccountId) {
                $laci = CashAccount::where('code', 'LACI_CASH')->first();
                if (! $laci) {
                    throw new NotFoundHttpException('Akun Laci Kas tidak ditemukan');
                }
                $targetAccountId = $laci->id;
            }

            $unpaidAmount = $trx->service_category === 'TARIK_TUNAI'
                ? (int) $trx->gross_fee
                : (int) $trx->customer_total;

            $cust = $trx->customer_name ?: '-';
            $this->ledgerService->applyMutations([[
                'cashAccountId' => $targetAccountId,
                'direction' => 'IN',
                'amount' => $unpaidAmount,
                'mutationType' => 'DEBT_SETTLEMENT',
                'referenceId' => $trx->id,
                'description' => "Pelunasan hutang {$trx->invoice_no} ({$cust})",
                'createdBy' => $user->id,
            ]]);

            $trx->update([
                'debt_paid' => true,
                'debt_paid_at' => now(),
                'payment_account_id' => $targetAccountId,
            ]);

            return $trx;
        });
    }
}
