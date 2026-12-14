<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            if (! Schema::hasColumn('page_views', 'js_verified_at')) {
                $table->timestamp('js_verified_at')->nullable()->after('engaged_at');
            }
            $table->index(['is_bot', 'created_at'], 'pv_bot_created_idx');
            $table->index(['is_bot', 'js_verified_at', 'created_at'], 'pv_bot_verified_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropIndex('pv_bot_created_idx');
            $table->dropIndex('pv_bot_verified_created_idx');

            if (Schema::hasColumn('page_views', 'js_verified_at')) {
                $table->dropColumn('js_verified_at');
            }
        });
    }
};
