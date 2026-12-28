<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->after('hls_path');
            $table->string('public_token', 40)->nullable()->unique()->after('published_at');
        });

        // Until now a recording was published as soon as it finished. Without
        // a date, the next edit would take it off the website.
        DB::table('zoom_recordings')
            ->whereIn('status', ['completed', 'manifested'])
            ->update(['published_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->dropUnique(['public_token']);
            $table->dropColumn(['published_at', 'public_token']);
        });
    }
};
