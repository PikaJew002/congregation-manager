<?php

use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_recipients', function (Blueprint $table) {
            $table->text('search_text')->nullable()->after('name');
        });

        EmailRecipient::indexSearch(EmailRecipient::query());
    }

    public function down(): void
    {
        Schema::table('email_recipients', function (Blueprint $table) {
            $table->dropColumn('search_text');
        });
    }
};
