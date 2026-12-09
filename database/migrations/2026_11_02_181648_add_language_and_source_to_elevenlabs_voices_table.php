<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive columns for the full voice-library sync: shared-library
     * voices expose a top-level `language` (account voices usually do not),
     * `free_users_allowed` documents the provider's tier restriction
     * honestly, and `source` distinguishes account voices from shared
     * library voices so the UI can badge them.
     */
    public function up(): void
    {
        Schema::table('elevenlabs_voices', function (Blueprint $table): void {
            $table->string('language', 20)->nullable()->after('accent');
            $table->boolean('free_users_allowed')->default(true)->after('preview_url');
            $table->string('source', 20)->nullable()->after('labels');

            $table->index('language');
            $table->index('use_case');
        });
    }

    public function down(): void
    {
        Schema::table('elevenlabs_voices', function (Blueprint $table): void {
            $table->dropIndex(['language']);
            $table->dropIndex(['use_case']);
            $table->dropColumn(['language', 'free_users_allowed', 'source']);
        });
    }
};
