<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each congregation keeps its recordings in its own Cloudflare R2 bucket. The
 * bucket, its key and its public address belong to the congregation, like the
 * MailChannels account, so any module that publishes public files can use them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->string('r2_account_id')->nullable()->after('delivery_events_checked_at');
            $table->string('r2_jurisdiction')->default('default')->after('r2_account_id');
            $table->string('r2_bucket')->nullable()->after('r2_jurisdiction');
            $table->string('r2_access_key_id')->nullable()->after('r2_bucket');
            $table->text('r2_secret_access_key')->nullable()->after('r2_access_key_id');
            $table->string('public_media_url')->nullable()->after('r2_secret_access_key');
            $table->json('storage_check')->nullable()->after('public_media_url');
            $table->timestamp('storage_checked_at')->nullable()->after('storage_check');
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn([
                'r2_account_id',
                'r2_jurisdiction',
                'r2_bucket',
                'r2_access_key_id',
                'r2_secret_access_key',
                'public_media_url',
                'storage_check',
                'storage_checked_at',
            ]);
        });
    }
};
