<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('stock', 10, 2)->default(0)->change();
            $table->decimal('cost_price', 10, 2)->nullable()->after('price');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->decimal('qty', 10, 2)->default(1)->change();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('qty', 10, 2)->change();
            $table->decimal('cost_price', 10, 2)->nullable()->after('price');
        });

        Schema::table('product_reviews', function (Blueprint $table) {
            $table->string('status', 20)->default('Approved')->index();
        });
    }

    public function down(): void
    {
        Schema::table('product_reviews', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('cost_price');
            $table->unsignedInteger('qty')->change();
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedInteger('qty')->default(1)->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('cost_price');
            $table->unsignedInteger('stock')->default(0)->change();
        });
    }
};
