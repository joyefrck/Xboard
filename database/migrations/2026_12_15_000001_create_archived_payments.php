<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_archived_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('paid_at')->index();
            $table->bigInteger('total_amount');
            $table->boolean('is_first');
        });
    }

    public function down(): void
    {
        if (DB::table('v2_archived_payments')->exists()) {
            throw new RuntimeException('已有匿名收款记录，不能删除归档表。');
        }
        Schema::drop('v2_archived_payments');
    }
};
