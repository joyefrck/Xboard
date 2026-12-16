<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasIndex('v2_order', ['user_id', 'paid_at', 'id'])) {
            return;
        }

        Schema::table('v2_order', function (Blueprint $table) {
            $table->index(['user_id', 'paid_at', 'id'], 'idx_v2_order_first_payment');
        });
    }

    public function down(): void
    {
        if (!Schema::hasIndex('v2_order', 'idx_v2_order_first_payment')) {
            return;
        }

        Schema::table('v2_order', function (Blueprint $table) {
            $table->dropIndex('idx_v2_order_first_payment');
        });
    }
};
