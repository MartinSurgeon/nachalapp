<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Three things:
| - Archiving: a member who stopped coming, moved or passed away is taken off the lists but kept,
|   with why, when and by whom, so they can be brought back.
| - Follow-up notes: what happened when someone called or visited a member. Ids come from the phone,
|   so a note written offline is never saved twice. Confidential ones are for administrators (and
|   the writer) only. "kind" is note, or archived / restored for the app's own entries.
| - Ministry leaders: which ministries each leader leads. A leader sees only those ministries' members.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index();
            $table->string('archive_reason', 30)->nullable();
            $table->string('archive_note', 500)->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('member_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Kept so the note still says who wrote it if their sign-in is removed.
            $table->string('author_name', 120);
            $table->string('kind', 12)->default('note');
            $table->string('reason', 60)->nullable();
            $table->text('body')->nullable();
            $table->boolean('confidential')->default(false);
            $table->date('contacted_on')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::create('ministry_leaders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ministry_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'ministry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ministry_leaders');
        Schema::dropIfExists('member_notes');
        Schema::table('members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('archived_by');
            $table->dropColumn(['archived_at', 'archive_reason', 'archive_note']);
        });
    }
};
