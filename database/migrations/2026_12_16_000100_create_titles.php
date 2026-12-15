<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Titles such as Bishop or Reverend. A member has at most one, shown in its short form
| before their name ("Rev. Kwame Mensah"). Soft deletes, so phones hear about removed titles.
| The church's own titles are added here, so the live site has them without seeding.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('titles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->string('short_name', 12)->nullable();
            // Which of the app's title colours it wears; chosen once, when the title is added.
            $table->unsignedTinyInteger('colour')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::table('members', function (Blueprint $table) {
            $table->foreignId('title_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        $now = now();
        DB::table('titles')->insert(array_map(fn (array $title) => $title + ['created_at' => $now, 'updated_at' => $now], [
            ['name' => 'Bishop', 'short_name' => 'Bp.', 'colour' => 0],
            ['name' => 'Reverend', 'short_name' => 'Rev.', 'colour' => 1],
            ['name' => 'Pastor', 'short_name' => 'Ps.', 'colour' => 2],
            ['name' => 'Minister Shepherd', 'short_name' => 'MS', 'colour' => 3],
        ]));
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('title_id');
        });
        Schema::dropIfExists('titles');
    }
};
