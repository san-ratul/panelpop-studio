<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Persistent multi-track editing timeline (the source of truth for
        // the final FFmpeg export). One timeline per video; data holds the
        // full track/clip graph; version is an optimistic-locking counter —
        // a save with a stale version is rejected instead of clobbering
        // concurrent edits.
        Schema::create('timelines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('video_id')->constrained()->cascadeOnDelete()->unique();
            $table->json('data');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timelines');
    }
};
