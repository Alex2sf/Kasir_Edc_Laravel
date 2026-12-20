<?php

namespace App\Services;

use App\Models\AdminFeeTier;
use App\Models\ServiceCatalog;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AdminFeesService
{
    public function calculate(string $serviceCatalogId, int $nominal): array
    {
        $catalog = ServiceCatalog::find($serviceCatalogId);
        if (! $catalog) {
            throw new NotFoundHttpException('Layanan tidak ditemukan');
        }

        $tier = AdminFeeTier::where('service_catalog_id', $serviceCatalogId)
            ->where('is_active', true)
            ->where('min_amount', '<=', $nominal)
            ->where('max_amount', '>=', $nominal)
            ->orderBy('min_amount')
            ->first();

        if ($tier) {
            return [
                'serviceCatalogId' => $serviceCatalogId,
                'nominal' => $nominal,
                'adminBank' => (int) $tier->admin_bank,
                'adminAgent' => (int) $tier->admin_agent,
                'tierId' => $tier->id,
                'matched' => true,
            ];
        }

        return [
            'serviceCatalogId' => $serviceCatalogId,
            'nominal' => $nominal,
            'adminBank' => (int) $catalog->default_admin_bank,
            'adminAgent' => (int) $catalog->default_admin_agent,
            'tierId' => null,
            'matched' => false,
        ];
    }
}
