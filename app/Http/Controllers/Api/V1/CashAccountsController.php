<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AccountMutation;
use App\Models\CashAccount;
use App\Services\LedgerService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CashAccountsController
{
    public function __construct(private readonly LedgerService $ledgerService) {}

    public function index(Request $request): JsonResponse
    {
        $includeInactive = $request->query('includeInactive') === 'true';
        $query = CashAccount::query();
        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        $accounts = $query->orderBy('sort_order')->orderBy('name')->get();

        return response()->json($accounts);
    }

    public function mutations(Request $request): JsonResponse
    {
        $query = AccountMutation::with([
            'cashAccount:id,code,name,type',
            'creator:id,username,name',
        ]);

        if ($request->filled('cashAccountId')) {
            $query->where('cash_account_id', $request->query('cashAccountId'));
        }
        if ($request->filled('mutationType')) {
            $query->where('mutation_type', $request->query('mutationType'));
        }
        if ($request->filled('from')) {
            $from = Carbon::parse($request->query('from'), 'Asia/Jakarta')->startOfDay();
            $query->where('mutated_at', '>=', $from);
        }
        if ($request->filled('to')) {
            $to = Carbon::parse($request->query('to'), 'Asia/Jakarta')->endOfDay();
            $query->where('mutated_at', '<=', $to);
        }

        $limit = min((int) ($request->query('limit', 200)), 500);
        $list = $query->orderByDesc('mutated_at')->orderByDesc('created_at')->limit($limit)->get();

        return response()->json($list);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', 'in:CASH,BANK,EWALLET,PROVIDER'],
            'initialBalance' => ['nullable', 'integer', 'min:0'],
            'sortOrder' => ['nullable', 'integer'],
        ]);

        $code = strtoupper(trim($data['code']));
        if (CashAccount::where('code', $code)->exists()) {
            throw new ConflictHttpException("Kode akun {$code} sudah terdaftar");
        }

        $userId = $request->user()->id;

        $account = DB::transaction(function () use ($data, $code, $userId) {
            $acc = CashAccount::create([
                'code' => $code,
                'name' => trim($data['name']),
                'type' => $data['type'],
                'balance' => 0,
                'sort_order' => $data['sortOrder'] ?? 99,
                'is_active' => true,
            ]);

            $init = (int) ($data['initialBalance'] ?? 0);
            if ($init > 0) {
                $this->ledgerService->applyMutations([[
                    'cashAccountId' => $acc->id,
                    'direction' => 'IN',
                    'amount' => $init,
                    'mutationType' => 'INITIAL_BALANCE',
                    'description' => "Saldo awal {$acc->name}",
                    'createdBy' => $userId,
                ]]);
            }

            return $acc->fresh();
        });

        return response()->json($account, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $account = CashAccount::find($id);
        if (! $account) {
            throw new NotFoundHttpException('Akun kas tidak ditemukan');
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'type' => ['sometimes', 'in:CASH,BANK,EWALLET,PROVIDER'],
            'isActive' => ['sometimes', 'boolean'],
            'sortOrder' => ['sometimes', 'integer'],
        ]);

        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = trim($data['name']);
        }
        if (array_key_exists('type', $data)) {
            $updates['type'] = $data['type'];
        }
        if (array_key_exists('isActive', $data)) {
            $updates['is_active'] = $data['isActive'];
        }
        if (array_key_exists('sortOrder', $data)) {
            $updates['sort_order'] = $data['sortOrder'];
        }

        $account->update($updates);

        return response()->json($account);
    }

    public function adjustInitial(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'newBalance' => ['required', 'integer', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        $userId = $request->user()->id;

        $account = DB::transaction(function () use ($id, $data, $userId) {
            $acc = CashAccount::find($id);
            if (! $acc) {
                throw new NotFoundHttpException('Akun kas tidak ditemukan');
            }

            $current = (int) $acc->balance;
            $next = (int) $data['newBalance'];
            $diff = $next - $current;
            if ($diff === 0) {
                return $acc;
            }

            $currFmt = number_format($current, 0, ',', '.');
            $nextFmt = number_format($next, 0, ',', '.');
            $desc = ! empty($data['description'])
                ? trim($data['description'])
                : "Penyesuaian saldo {$acc->name} (Rp {$currFmt} ke Rp {$nextFmt})";

            $this->ledgerService->applyMutations([[
                'cashAccountId' => $acc->id,
                'direction' => $diff > 0 ? 'IN' : 'OUT',
                'amount' => abs($diff),
                'mutationType' => 'INITIAL_BALANCE',
                'description' => $desc,
                'createdBy' => $userId,
            ]]);

            return $acc->fresh();
        });

        return response()->json($account);
    }

    public function transfer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fromAccountId' => ['required', 'uuid'],
            'toAccountId' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'transferFee' => ['nullable', 'integer', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        if ($data['fromAccountId'] === $data['toAccountId']) {
            throw new BadRequestHttpException('Akun asal dan tujuan tidak boleh sama');
        }

        $fee = (int) ($data['transferFee'] ?? 0);
        $amount = (int) $data['amount'];
        $userId = $request->user()->id;

        $res = DB::transaction(function () use ($data, $amount, $fee, $userId) {
            $from = CashAccount::find($data['fromAccountId']);
            $to = CashAccount::find($data['toAccountId']);
            if (! $from || ! $to) {
                throw new NotFoundHttpException('Akun asal atau tujuan tidak ditemukan');
            }

            $desc = ! empty($data['description'])
                ? trim($data['description'])
                : "Pindah saldo {$from->name} ke {$to->name}";
            $feeFmt = number_format($fee, 0, ',', '.');

            $this->ledgerService->applyMutations([
                [
                    'cashAccountId' => $from->id,
                    'direction' => 'OUT',
                    'amount' => $amount + $fee,
                    'mutationType' => 'TRANSFER_BETWEEN',
                    'description' => $fee > 0 ? "{$desc} (termasuk biaya transfer Rp {$feeFmt})" : $desc,
                    'createdBy' => $userId,
                ],
                [
                    'cashAccountId' => $to->id,
                    'direction' => 'IN',
                    'amount' => $amount,
                    'mutationType' => 'TRANSFER_BETWEEN',
                    'description' => $desc,
                    'createdBy' => $userId,
                ],
            ]);

            return [
                'fromAccount' => $from->fresh(),
                'toAccount' => $to->fresh(),
            ];
        });

        return response()->json($res);
    }

    public function operational(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cashAccountId' => ['required', 'uuid'],
            'type' => ['required', 'in:OPERATIONAL_IN,OPERATIONAL_OUT'],
            'amount' => ['required', 'integer', 'min:1'],
            'description' => ['required', 'string'],
        ]);

        $userId = $request->user()->id;

        $mutation = DB::transaction(function () use ($data, $userId) {
            $created = $this->ledgerService->applyMutations([[
                'cashAccountId' => $data['cashAccountId'],
                'direction' => $data['type'] === 'OPERATIONAL_IN' ? 'IN' : 'OUT',
                'amount' => (int) $data['amount'],
                'mutationType' => $data['type'],
                'description' => trim($data['description']),
                'createdBy' => $userId,
            ]]);

            return $created[0];
        });

        return response()->json($mutation, 201);
    }
}
