<?php

use App\Modules\ZoomRecordings\Actions\IndexRecordingSearch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->text('search_text')->nullable()->after('torah_portion');
        });

        app(IndexRecordingSearch::class)->handle();
    }

    public function down(): void
    {
        Schema::table('zoom_recordings', function (Blueprint $table) {
            $table->dropColumn('search_text');
        });
    }
};
