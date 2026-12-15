<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| A phone number (stored as +233241234567) and email for each member, so the
| directory can call, text or WhatsApp them in one tap.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('location');
            $table->string('email', 120)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn(['phone', 'email']);
        });
    }
};
