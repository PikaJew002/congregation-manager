<?php

use App\Modules\Email\Models\EmailRun;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_runs', function (Blueprint $table) {
            $table->text('search_text')->nullable()->after('subject');
        });

        EmailRun::indexSearch(EmailRun::query()->with('email'));
    }

    public function down(): void
    {
        Schema::table('email_runs', function (Blueprint $table) {
            $table->dropColumn('search_text');
        });
    }
};
