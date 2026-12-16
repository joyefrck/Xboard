<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const NAME = 'idx_stat_user_dashboard_traffic';
    private const COLUMNS = ['record_at', 'user_id', 'u', 'd'];

    public function up(): void
    {
        foreach (Schema::getIndexes('v2_stat_user') as $index) {
            if (array_slice($index['columns'], 0, count(self::COLUMNS)) === self::COLUMNS) {
                return;
            }
        }

        Schema::table('v2_stat_user', function (Blueprint $table) {
            $table->index(self::COLUMNS, self::NAME);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('v2_stat_user', self::NAME)) {
            Schema::table('v2_stat_user', function (Blueprint $table) {
                $table->dropIndex(self::NAME);
            });
        }
    }
};
