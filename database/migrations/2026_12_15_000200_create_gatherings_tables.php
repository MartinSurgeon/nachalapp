<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Attendance. A gathering is one service or meeting on one day ("Sunday service,
| 14 December"); gathering_member lists who was there. Phones make the ids, so
| attendance can be taken offline.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gatherings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 80);
            $table->date('held_on');
            // Set for a ministry's own meeting; empty for church-wide services.
            $table->foreignId('ministry_id')->nullable()->constrained()->nullOnDelete();
            // People who came but aren't in the directory.
            $table->unsignedInteger('visitor_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
            $table->index('held_on');
        });

        Schema::create('gathering_member', function (Blueprint $table) {
            $table->foreignUuid('gathering_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained()->cascadeOnDelete();
            $table->primary(['gathering_id', 'member_id']);
            $table->index('member_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gathering_member');
        Schema::dropIfExists('gatherings');
    }
};
