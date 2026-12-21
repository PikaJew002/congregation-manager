<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zoom's webhook download URLs run to roughly 500 characters, past a
 * VARCHAR(255), so MySQL refused the insert and the webhook returned 500.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->text('download_url')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->string('download_url')->nullable()->change();
        });
    }
};
