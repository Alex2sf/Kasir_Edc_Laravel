<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // PPOB: kasir mengisi modal dan total bayar, sama seperti pulsa.
        DB::table('service_catalogs')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'code' => 'TIKET',
            'name' => 'Tiket',
            'category' => 'PPOB',
            'sort_order' => 8,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('service_catalogs')->where('code', 'TIKET')->update(['is_active' => false]);
    }
};
