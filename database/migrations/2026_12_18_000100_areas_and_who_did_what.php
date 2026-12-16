<?php

use App\Support\Areas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Where people live, in three parts instead of one typed box:
|   area             picked from a list the church keeps (Adenta, Kasoa…), so grouping and texting by area are exact
|   directions       typed freely: landmarks that help someone find the house
|   digital_address  their Ghana Post GPS address, such as GA-123-4567
|
| The places already typed become the first list of areas. Spellings that differ only in capitals
| or spaces ("adenta", "Adenta ") become one area. The old "location" column stays, holding the
| area's name, for phones still on an older version of the app.
|
| Also records who added each worker, and when someone last changed a member's details
| (edited_at: unlike updated_at, it doesn't move when a title is renamed or a relative is linked).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('areas', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // Set when this area was merged into another: changes made offline still land in the right place.
            $table->foreignId('merged_into_id')->nullable()->constrained('areas')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::table('members', function (Blueprint $table) {
            $table->foreignId('area_id')->nullable()->after('location')->constrained()->nullOnDelete();
            $table->string('directions', 300)->nullable()->after('area_id');
            $table->string('digital_address', 16)->nullable()->after('directions');
            $table->timestamp('edited_at')->nullable()->after('updated_by');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Areas::fromTypedLocations();

        // Best guess for changes made before this was recorded.
        DB::table('members')->whereNotNull('updated_by')->update(['edited_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
        Schema::table('members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('area_id');
            $table->dropColumn(['directions', 'digital_address', 'edited_at']);
        });
        Schema::dropIfExists('areas');
    }
};
