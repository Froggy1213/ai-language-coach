<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('level_source', ['voice_interview', 'monologue', 'self_selected', 'skipped', 'calibrated'])
                ->nullable()
                ->after('current_level');
            $table->enum('previous_level', ['A1', 'A2', 'B1', 'B2', 'C1'])
                ->nullable()
                ->after('level_source');
            $table->timestamp('level_placed_at')->nullable()->after('previous_level');
            $table->timestamp('last_calibrated_at')->nullable()->after('level_placed_at');
            $table->timestamp('calibration_dismissed_at')->nullable()->after('last_calibrated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'level_source',
                'previous_level',
                'level_placed_at',
                'last_calibrated_at',
                'calibration_dismissed_at',
            ]);
        });
    }
};
