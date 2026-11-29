<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The public address belongs to the congregation's bucket, so it moves to the
 * congregation's storage settings. A congregation that already set one keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('zoom_recording_settings', 'public_base_url')) {
            return;
        }

        DB::table('zoom_recording_settings')
            ->whereNotNull('public_base_url')
            ->where('public_base_url', '!=', '')
            ->orderBy('id')
            ->each(function (object $settings) {
                DB::table('teams')
                    ->where('id', $settings->team_id)
                    ->whereNull('public_media_url')
                    ->update(['public_media_url' => rtrim((string) $settings->public_base_url, '/')]);
            });

        Schema::table('zoom_recording_settings', function (Blueprint $table) {
            $table->dropColumn('public_base_url');
        });
    }

    public function down(): void
    {
        Schema::table('zoom_recording_settings', function (Blueprint $table) {
            $table->string('public_base_url')->nullable();
        });

        DB::table('teams')->whereNotNull('public_media_url')->orderBy('id')->each(function (object $team) {
            DB::table('zoom_recording_settings')
                ->where('team_id', $team->id)
                ->update(['public_base_url' => $team->public_media_url]);
        });
    }
};
