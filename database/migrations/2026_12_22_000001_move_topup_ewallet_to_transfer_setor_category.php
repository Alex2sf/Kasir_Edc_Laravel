<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('service_catalogs')
            ->where('code', 'TOPUP_EWALLET')
            ->update(['category' => 'TRANSFER_SETOR']);
    }

    public function down(): void
    {
        DB::table('service_catalogs')
            ->where('code', 'TOPUP_EWALLET')
            ->update(['category' => 'PPOB']);
    }
};
