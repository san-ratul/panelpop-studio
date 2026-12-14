<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Private voice sample uploads (voice-cloning reference audio).
        // Stored on the private media disk; NEVER publicly accessible.
        Schema::create('voice_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 50)->default('media-private');
            $table->string('path', 1024);
            $table->string('original_filename', 255)->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('status', 20)->default('ready');
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        // Reusable custom voice profiles across ALL of a user's projects.
        // kind: cloned (reference-audio conditioning) | preset (provider
        // voice library entry saved for quick reuse). Consent metadata is
        // mandatory for cloned voices (SECURITY.md: only the voice owner
        // may clone; explicit consent recorded).
        Schema::create('voice_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('kind', 20)->default('cloned');
            $table->string('provider', 60);
            $table->string('model', 120)->nullable();
            $table->string('provider_voice_id', 120)->nullable();
            $table->foreignId('voice_sample_id')->nullable()->constrained('voice_samples')->nullOnDelete();
            $table->text('reference_text')->nullable();
            $table->string('language', 20)->nullable();
            $table->string('accent', 80)->nullable();
            $table->string('gender', 20)->nullable();
            $table->json('meta')->nullable();

            // Consent/ownership record for cloned voices.
            $table->timestamp('consent_confirmed_at')->nullable();
            $table->string('consent_statement', 255)->nullable();

            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('provider');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_profiles');
        Schema::dropIfExists('voice_samples');
    }
};
