<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What an administrator lets each worker do, besides looking people up.
        Schema::table('users', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('role');
        });

        // Workers could already take attendance, so they keep that.
        DB::table('users')->where('role', 'worker')->update(['permissions' => json_encode(['take_attendance'])]);

        // Church-wide settings changed in the app, such as the birthday text.
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->json('value');
            $table->timestamps();
        });

        // One send: the same text to a group of people. The id is made on the phone,
        // so a retried send is recognised and never goes out twice.
        Schema::create('text_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 20)->default('announcement'); // announcement, birthday
            $table->text('body');
            $table->string('audience', 120)->nullable();
            $table->boolean('unicode')->default(false);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('credits')->default(0);
            $table->string('status', 20)->default('sending'); // sending, sent, partly, failed
            $table->string('error')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('text_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('text_message_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('member_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 160);
            $table->string('phone', 20);
            $table->unsignedSmallInteger('parts')->default(1);
            $table->string('status', 20)->default('sending'); // sending, sent, failed
            $table->unsignedSmallInteger('code')->nullable();
            $table->string('reason')->nullable();
            $table->string('provider_id', 80)->nullable();
            $table->timestamps();
            $table->index(['member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_recipients');
        Schema::dropIfExists('text_messages');
        Schema::dropIfExists('settings');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
