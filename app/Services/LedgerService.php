<?php

namespace App\Services;

use App\Models\AccountMutation;
use App\Models\CashAccount;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class LedgerService
{
    /**
     * Atomically applies balance mutations inside an active DB::transaction
     * with deterministic row locking (sorted by cash_account_id).
     *
     * @param  array<int, array{
     *   cashAccountId: string,
     *   direction: 'IN'|'OUT',
     *   amount: int,
     *   mutationType: string,
     *   referenceId?: string|null,
     *   description: string,
     *   createdBy: string,
     *   mutatedAt?: \DateTimeInterface|null,
     *   allowNegative?: bool
     * }>  $inputs
     * @return array<int, AccountMutation>
     */
    public function applyMutations(array $inputs): array
    {
        if (empty($inputs)) {
            return [];
        }

        $uniqueIds = array_values(array_unique(array_map(fn ($i) => $i['cashAccountId'], $inputs)));
        sort($uniqueIds);

        $accounts = CashAccount::whereIn('id', $uniqueIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($uniqueIds as $id) {
            if (! $accounts->has($id)) {
                throw new NotFoundHttpException("Akun kas {$id} tidak ditemukan");
            }
            if (! $accounts->get($id)->is_active) {
                $acc = $accounts->get($id);
                throw new BadRequestHttpException(
                    "Akun {$acc->name} sudah dihapus. Buat lagi lewat Akun Baru dengan kode {$acc->code} untuk memakainya"
                );
            }
        }

        $created = [];

        foreach ($inputs as $item) {
            $amount = (int) $item['amount'];
            if ($amount < 0) {
                throw new BadRequestHttpException("Nominal mutasi tidak valid: {$amount}");
            }
            if ($amount === 0) {
                continue;
            }

            /** @var CashAccount $account */
            $account = $accounts->get($item['cashAccountId']);
            $balanceBefore = (int) $account->balance;
            $delta = $item['direction'] === 'IN' ? $amount : -$amount;
            $balanceAfter = $balanceBefore + $delta;

            $allowNegative = (bool) ($item['allowNegative'] ?? false);
            if (! $allowNegative && $balanceAfter < 0) {
                $availFmt = number_format($balanceBefore, 0, ',', '.');
                $needFmt = number_format($amount, 0, ',', '.');
                throw new BadRequestHttpException(
                    "Saldo akun {$account->name} tidak mencukupi (tersedia Rp {$availFmt}, butuh Rp {$needFmt})"
                );
            }

            $account->balance = $balanceAfter;
            $account->save();

            $created[] = AccountMutation::create([
                'cash_account_id' => $account->id,
                'direction' => $item['direction'],
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'mutation_type' => $item['mutationType'],
                'reference_id' => $item['referenceId'] ?? null,
                'description' => $item['description'],
                'created_by' => $item['createdBy'],
                'mutated_at' => $item['mutatedAt'] ?? now(),
            ]);
        }

        return $created;
    }
}
