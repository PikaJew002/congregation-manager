<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A recording can also arrive as an MP4 uploaded from the browser straight to
 * the congregation's bucket. While that upload is in progress, this holds the
 * multipart upload's id, size and part size.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->json('upload')->nullable()->after('source_height');
        });
    }

    public function down(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->dropColumn('upload');
        });
    }
};
