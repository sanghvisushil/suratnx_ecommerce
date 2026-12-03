<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('refund_status', 20)->nullable()->after('payment_status');
            $table->string('refund_token', 23)->nullable()->after('refund_status');
            $table->string('refund_request_id', 100)->nullable()->unique()->after('refund_token');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['refund_request_id']);
            $table->dropColumn(['refund_status', 'refund_token', 'refund_request_id']);
        });
    }
};
