<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A congregation can keep several email lists. Each address is still one
 * contact (email_recipients), whose status says whether it gets any mail at
 * all; a contact can be on any number of lists, and leaves a list on its own
 * by unsubscribing from it. Each email goes to the lists and the individual
 * contacts chosen for it, and each run keeps which ones it went to, so its
 * unsubscribe links name the right lists.
 *
 * Every congregation's contacts go onto a list named "Everyone", and every
 * email goes to it, so the same people keep getting the same emails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('description')->nullable();
            $table->timestamps();

            $table->unique(['team_id', 'name']);
        });

        Schema::create('email_list_recipient', function (Blueprint $table) {
            $table->id();
            $table->foreignId('email_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_recipient_id')->constrained()->cascadeOnDelete();
            // Set when the person unsubscribed from this list themselves.
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamps();

            $table->unique(['email_list_id', 'email_recipient_id']);
        });

        Schema::create('email_email_list', function (Blueprint $table) {
            $table->foreignId('email_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_list_id')->constrained()->cascadeOnDelete();

            $table->primary(['email_id', 'email_list_id']);
        });

        Schema::create('email_email_recipient', function (Blueprint $table) {
            $table->foreignId('email_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_recipient_id')->constrained()->cascadeOnDelete();

            $table->primary(['email_id', 'email_recipient_id']);
        });

        Schema::table('email_runs', function (Blueprint $table) {
            // Null on runs from before lists: those went to everyone.
            $table->json('list_ids')->nullable()->after('body');
            $table->json('recipient_ids')->nullable()->after('list_ids');
        });

        $teams = DB::table('email_recipients')->distinct()->pluck('team_id')
            ->merge(DB::table('emails')->distinct()->pluck('team_id'))
            ->unique();

        foreach ($teams as $teamId) {
            $now = now();
            $listId = DB::table('email_lists')->insertGetId([
                'team_id' => $teamId,
                'name' => 'Everyone',
                'description' => 'Everyone who was on the email list before there were lists.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('email_recipients')->where('team_id', $teamId)->orderBy('id')->pluck('id')
                ->chunk(500)
                ->each(fn ($ids) => DB::table('email_list_recipient')->insert($ids->map(fn ($id) => [
                    'email_list_id' => $listId,
                    'email_recipient_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all()));

            DB::table('emails')->where('team_id', $teamId)->orderBy('id')->pluck('id')
                ->each(fn ($id) => DB::table('email_email_list')->insert(['email_id' => $id, 'email_list_id' => $listId]));
        }
    }

    public function down(): void
    {
        Schema::table('email_runs', function (Blueprint $table) {
            $table->dropColumn(['list_ids', 'recipient_ids']);
        });

        Schema::dropIfExists('email_email_recipient');
        Schema::dropIfExists('email_email_list');
        Schema::dropIfExists('email_list_recipient');
        Schema::dropIfExists('email_lists');
    }
};
