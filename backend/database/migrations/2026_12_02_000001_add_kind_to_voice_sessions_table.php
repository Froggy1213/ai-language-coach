<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_sessions', function (Blueprint $table) {
            $table->enum('kind', ['lesson', 'scenario', 'assessment'])
                ->default('lesson')
                ->after('scenario_code');

            $table->index(['user_id', 'kind', 'status'], 'idx_voice_sessions_user_kind_status');
        });

        DB::table('voice_sessions')
            ->whereNotNull('scenario_code')
            ->update(['kind' => 'scenario']);
    }

    public function down(): void
    {
        Schema::table('voice_sessions', function (Blueprint $table) {
            $table->dropIndex('idx_voice_sessions_user_kind_status');
            $table->dropColumn('kind');
        });
    }
};
