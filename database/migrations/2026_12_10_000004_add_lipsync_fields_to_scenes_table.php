<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dialogue-driven lip-sync results per scene. The lipsync asset is a
        // NEW artifact (original video clip is never overwritten); audio
        // replacement later marks the result stale so it can be
        // regenerated without silently discarding it.
        Schema::table('scenes', function (Blueprint $table): void {
            $table->foreignId('lipsync_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('lipsync_status', 20)->default('none');
            $table->timestamp('lipsync_stale_at')->nullable();
            $table->json('lipsync_meta')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('scenes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lipsync_asset_id');
            $table->dropColumn('lipsync_status');
            $table->dropColumn('lipsync_stale_at');
            $table->dropColumn('lipsync_meta');
        });
    }
};
