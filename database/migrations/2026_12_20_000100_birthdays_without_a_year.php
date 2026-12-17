<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
  A birthday can be known without the year: "25 December", no year. members.birthday holds the
  day and month ("12-25") for everyone with a birthday, so birthday texts and the birthday lists
  need only that column. date_of_birth stays the full date, and is empty when the year isn't known.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->char('birthday', 5)->nullable()->after('date_of_birth')->index();
        });

        // Everyone with a date of birth already has a birthday.
        DB::table('members')->whereNotNull('date_of_birth')->orderBy('id')->select(['id', 'date_of_birth'])
            ->chunk(500, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('members')->where('id', $row->id)->update(['birthday' => substr((string) $row->date_of_birth, 5, 5)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['birthday']);
            $table->dropColumn('birthday');
        });
    }
};
