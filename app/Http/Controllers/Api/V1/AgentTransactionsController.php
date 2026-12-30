<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AgentTransaction;
use App\Services\AgentTransactionsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentTransactionsController
{
    public function __construct(private readonly AgentTransactionsService $service) {}

    public function index(Request $request): JsonResponse
    {
        $query = AgentTransaction::with([
            'serviceCatalog:id,code,name,category',
            'sourceAccount:id,code,name,type',
            'paymentAccount:id,code,name,type',
            'creator:id,username,name',
        ]);

        if ($request->filled('category')) {
            $query->where('service_category', $request->query('category'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->query('debtOnly') === 'true') {
            $query->where('is_debt', true)->where('debt_paid', false)->where('status', 'COMPLETED');
        }
        if ($request->query('cashPendingOnly') === 'true') {
            $query->where('cash_pending', true)->where('status', 'COMPLETED');
        }
        if ($request->filled('from')) {
            $from = Carbon::parse($request->query('from'), 'Asia/Jakarta')->startOfDay();
            $query->where('transacted_at', '>=', $from);
        }
        if ($request->filled('to')) {
            $to = Carbon::parse($request->query('to'), 'Asia/Jakarta')->endOfDay();
            $query->where('transacted_at', '<=', $to);
        }

        $list = $query->orderByDesc('transacted_at')->limit(300)->get();

        return response()->json($list);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'serviceCatalogId' => ['required', 'uuid'],
            'sourceAccountId' => ['nullable', 'uuid'],
            'paymentAccountId' => ['nullable', 'uuid'],
            'nominal' => ['required', 'integer', 'min:1'],
            'adminBank' => ['nullable', 'integer', 'min:0'],
            'adminAgent' => ['nullable', 'integer', 'min:0'],
            'ownerPin' => ['nullable', 'string'],
            'withdrawFeeMode' => ['nullable', 'in:SEPARATE_CASH,DEDUCT_FROM_CASH'],
            'isDebt' => ['nullable', 'boolean'],
            'cashPending' => ['nullable', 'boolean'],
            'customerName' => ['nullable', 'string', 'max:120'],
            'referenceNo' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string'],
        ]);

        $trx = $this->service->create($data, $request->user());

        return response()->json($trx, 201);
    }

    public function voidTx(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string'],
            'ownerPin' => ['nullable', 'string'],
        ]);

        return response()->json(
            $this->service->voidTransaction($id, $data['reason'], $request->user(), $data['ownerPin'] ?? null)
        );
    }

    public function handOverCash(Request $request, string $id): JsonResponse
    {
        return response()->json($this->service->handOverCash($id, $request->user()));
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
