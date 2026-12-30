<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Fee / jasa hanya menerima uang, tidak punya akun sumber.
        Schema::table('agent_transactions', function (Blueprint $table) {
            $table->uuid('source_account_id')->nullable()->change();
        });

        foreach (['FEE_BRILINK' => ['Fee BRILink', 10], 'JASA_TRANSFER' => ['Jasa Transfer', 11]] as $code => [$name, $sort]) {
            DB::table('service_catalogs')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'code' => $code,
                'name' => $name,
                'category' => 'FEE',
                'sort_order' => $sort,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('service_catalogs')
            ->whereIn('code', ['FEE_BRILINK', 'JASA_TRANSFER'])
            ->update(['is_active' => false]);
    }
};
