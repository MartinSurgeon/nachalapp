<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Services and churches inside Nachal (First service, Saved Church and its J, K and I church).
| An administrator puts people in each one, person by person or a whole ministry at once, and
| chooses the ushers who may mark its attendance. An open one (Midweek service) lists everyone.
| A church with parts (Saved Church) has no list of its own: each part has one.
|
| Attendance also records who marked each person and when, and each phone's own visitor count,
| so two ushers counting visitors at two doors add up instead of overwriting each other.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // Set for a part, such as K church inside Saved Church. One level only.
            $table->foreignId('parent_id')->nullable()->constrained('services')->nullOnDelete();
            // Everyone in the church is on its list, not only the people put in it.
            $table->boolean('open')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::create('member_service', function (Blueprint $table) {
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained()->cascadeOnDelete();
            $table->primary(['service_id', 'member_id']);
            $table->index('member_id');
        });

        // Whole ministries in a service: anyone who joins the ministry later is in it too.
        Schema::create('ministry_service', function (Blueprint $table) {
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ministry_id')->constrained()->cascadeOnDelete();
            $table->primary(['service_id', 'ministry_id']);
        });

        // Who may mark its attendance. Ushers of a church with parts mark every part.
        Schema::create('service_usher', function (Blueprint $table) {
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['service_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('gatherings', function (Blueprint $table) {
            $table->foreignId('service_id')->nullable()->after('ministry_id')->constrained()->nullOnDelete();
        });

        Schema::table('gathering_member', function (Blueprint $table) {
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at')->nullable();
        });

        // Each phone's own visitor count for a list; the list's count is their sum.
        Schema::create('gathering_visitors', function (Blueprint $table) {
            $table->foreignUuid('gathering_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 40);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('count')->default(0);
            $table->timestamps();
            $table->primary(['gathering_id', 'device_id']);
        });

        // Visitors already counted stay counted.
        $now = now();
        DB::table('gatherings')->where('visitor_count', '>', 0)->orderBy('id')->each(function ($g) use ($now) {
            DB::table('gathering_visitors')->insert([
                'gathering_id' => $g->id,
                'device_id' => 'before-update',
                'count' => $g->visitor_count,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gathering_visitors');
        Schema::table('gathering_member', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marked_by');
            $table->dropColumn('marked_at');
        });
        Schema::table('gatherings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_id');
        });
        Schema::dropIfExists('service_usher');
        Schema::dropIfExists('ministry_service');
        Schema::dropIfExists('member_service');
        Schema::dropIfExists('services');
    }
};
