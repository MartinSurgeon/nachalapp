<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| 1. Relationships are between people in the church (husband, mother, brother...),
|    not marital status. Each link is stored both ways: "Kwame is Ama's spouse"
|    and "Ama is Kwame's spouse".
| 2. Workers are added by an administrator with a one-time sign-in code, and
|    choose their own password the first time they sign in.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_relatives', function (Blueprint $table) {
            $table->foreignUuid('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignUuid('relative_id')->constrained('members')->cascadeOnDelete();
            // What the relative is to the member, e.g. "parent": relative_id is member_id's parent.
            $table->string('kind', 30);
            $table->primary(['member_id', 'relative_id']);
        });

        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('relationship');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_set_password')->default(false)->after('password');
            $table->string('role', 20)->default('worker')->change();
        });

        DB::table('users')->where('role', 'viewer')->update(['role' => 'worker']);
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'worker')->update(['role' => 'viewer']);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_set_password');
            $table->string('role', 20)->default('viewer')->change();
        });

        Schema::table('members', function (Blueprint $table) {
            $table->string('relationship', 30)->nullable()->after('date_of_birth');
        });

        Schema::dropIfExists('member_relatives');
    }
};
