<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| When each service or church is held: its days and its start and end times, like First service
| on Sundays from 7:00 to 9:30am. Marking opens an hour before it starts and closes when it ends.
| A part with no times of its own (K church) uses its church's. One with no set time can be
| marked at any time, as before.
|
| An administrator, or someone they allow, can keep a list open after it closes: when the
| service runs late, or to fix a mistake. The list remembers until when, who chose it and when.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            // The days it is held, 0 for Sunday to 6 for Saturday, like "0" or "0,3". Empty: any day.
            $table->string('days', 20)->nullable()->after('open');
            // Church time (Ghana). An end before the start means it ends the next morning.
            $table->time('starts_at')->nullable()->after('days');
            $table->time('ends_at')->nullable()->after('starts_at');
        });

        Schema::table('gatherings', function (Blueprint $table) {
            $table->timestamp('open_until')->nullable()->after('service_id');
            $table->foreignId('opened_by')->nullable()->after('open_until')->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable()->after('opened_by');
        });
    }

    public function down(): void
    {
        Schema::table('gatherings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('opened_by');
            $table->dropColumn(['open_until', 'opened_at']);
        });
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn(['days', 'starts_at', 'ends_at']);
        });
    }
};
