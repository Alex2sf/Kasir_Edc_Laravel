<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Grosir aktif hanya jika harga dan minimal beli sama-sama > 0 (lihat Product::hasWholesale).
        Schema::table('products', function (Blueprint $table) {
            $table->bigInteger('wholesale_price')->default(0)->after('sell_price');
            $table->integer('wholesale_min_qty')->default(0)->after('wholesale_price');
        });

        Schema::table('physical_sale_items', function (Blueprint $table) {
            $table->string('price_type', 20)->default('RETAIL')->after('hpp');
        });
    }

    public function down(): void
    {
        Schema::table('physical_sale_items', function (Blueprint $table) {
            $table->dropColumn('price_type');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['wholesale_price', 'wholesale_min_qty']);
        });
    }
};
