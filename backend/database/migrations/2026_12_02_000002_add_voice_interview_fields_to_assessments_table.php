<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->unsignedBigInteger('voice_session_id')->nullable()->after('user_id');
            $table->enum('source', ['monologue', 'voice_interview'])
                ->default('monologue')
                ->after('voice_session_id');
            $table->string('audio_url', 512)->nullable()->change();

            $table->unique('voice_session_id', 'uq_assessments_voice_session');
            $table->foreign('voice_session_id', 'fk_assessments_voice_session')
                ->references('id')
                ->on('voice_sessions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->dropForeign('fk_assessments_voice_session');
            $table->dropUnique('uq_assessments_voice_session');
            $table->dropColumn(['voice_session_id', 'source']);
            $table->string('audio_url', 512)->nullable(false)->change();
        });
    }
};
