<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_transactions', function (Blueprint $table) {
            // Tarik tunai: uang sudah masuk ke agen, tapi belum diambil pelanggan.
            $table->boolean('cash_pending')->default(false);
            $table->timestamp('cash_taken_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_transactions', function (Blueprint $table) {
            $table->dropColumn(['cash_pending', 'cash_taken_at']);
        });
    }
};
