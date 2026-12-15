<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_scenarios', function (Blueprint $table): void {
            $table->json('draft_data')->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('custom_scenarios', function (Blueprint $table): void {
            $table->dropColumn('draft_data');
        });
    }
};
