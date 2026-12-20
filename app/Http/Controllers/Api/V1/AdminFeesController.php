<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AdminFeeTier;
use App\Models\ServiceCatalog;
use App\Services\AdminFeesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AdminFeesController
{
    public function __construct(private readonly AdminFeesService $service) {}

    public function listCatalogs(): JsonResponse
    {
        $catalogs = ServiceCatalog::where('is_active', true)
            ->with(['tiers' => function ($q) {
                $q->where('is_active', true)->orderBy('min_amount');
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json($catalogs);
    }

    public function listTiers(Request $request): JsonResponse
    {
        $query = AdminFeeTier::with('serviceCatalog:id,code,name,category');
        if ($request->filled('serviceCatalogId')) {
            $query->where('service_catalog_id', $request->query('serviceCatalogId'));
        }

        $tiers = $query->orderBy('service_catalog_id')->orderBy('min_amount')->get();

        return response()->json($tiers);
    }

    public function calculate(Request $request): JsonResponse
    {
        $serviceCatalogId = (string) $request->query('serviceCatalogId', '');
        $nominal = (int) $request->query('nominal', 0);

        return response()->json($this->service->calculate($serviceCatalogId, $nominal));
    }

    public function createTier(Request $request): JsonResponse
    {
        $data = $request->validate([
            'serviceCatalogId' => ['required', 'uuid'],
            'minAmount' => ['required', 'integer', 'min:0'],
            'maxAmount' => ['required', 'integer', 'min:0'],
            'adminBank' => ['required', 'integer', 'min:0'],
            'adminAgent' => ['required', 'integer', 'min:0'],
        ]);

        if ($data['maxAmount'] < $data['minAmount']) {
            throw new BadRequestHttpException('Nominal maksimal harus >= nominal minimal');
        }

        if (! ServiceCatalog::where('id', $data['serviceCatalogId'])->exists()) {
            throw new NotFoundHttpException('Layanan tidak ditemukan');
        }

        $tier = AdminFeeTier::create([
            'service_catalog_id' => $data['serviceCatalogId'],
            'min_amount' => $data['minAmount'],
            'max_amount' => $data['maxAmount'],
            'admin_bank' => $data['adminBank'],
            'admin_agent' => $data['adminAgent'],
            'is_active' => true,
        ]);

        return response()->json($tier, 201);
    }

    public function updateTier(Request $request, string $id): JsonResponse
    {
        $tier = AdminFeeTier::find($id);
        if (! $tier) {
            throw new NotFoundHttpException('Tier tarif tidak ditemukan');
        }

        $data = $request->validate([
            'minAmount' => ['sometimes', 'integer', 'min:0'],
            'maxAmount' => ['sometimes', 'integer', 'min:0'],
            'adminBank' => ['sometimes', 'integer', 'min:0'],
            'adminAgent' => ['sometimes', 'integer', 'min:0'],
            'isActive' => ['sometimes', 'boolean'],
        ]);

        $nextMin = (int) ($data['minAmount'] ?? $tier->min_amount);
        $nextMax = (int) ($data['maxAmount'] ?? $tier->max_amount);
        if ($nextMax < $nextMin) {
            throw new BadRequestHttpException('Nominal maksimal harus >= nominal minimal');
        }

        $updates = [];
        if (array_key_exists('minAmount', $data)) {
            $updates['min_amount'] = $data['minAmount'];
        }
        if (array_key_exists('maxAmount', $data)) {
            $updates['max_amount'] = $data['maxAmount'];
        }
        if (array_key_exists('adminBank', $data)) {
            $updates['admin_bank'] = $data['adminBank'];
        }
        if (array_key_exists('adminAgent', $data)) {
            $updates['admin_agent'] = $data['adminAgent'];
        }
        if (array_key_exists('isActive', $data)) {
            $updates['is_active'] = $data['isActive'];
        }

        $tier->update($updates);

        return response()->json($tier);
    }

    public function deleteTier(string $id): JsonResponse
    {
        $tier = AdminFeeTier::find($id);
        if (! $tier) {
            throw new NotFoundHttpException('Tier tarif tidak ditemukan');
        }

        $tier->delete();

        return response()->json(['deleted' => true, 'id' => $id]);
    }
}
