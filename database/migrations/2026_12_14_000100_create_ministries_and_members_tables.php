<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ministries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->timestamps();
            // Soft deletes let phones learn about deletions when they sync.
            $table->softDeletes();
            $table->index('updated_at');
        });

        Schema::create('members', function (Blueprint $table) {
            // UUIDs so a phone can create a member while offline and keep the same id.
            $table->uuid('id')->primary();
            $table->string('first_name', 80);
            $table->string('last_name', 80);
            $table->string('gender', 20);
            $table->date('date_of_birth')->nullable();
            $table->string('relationship', 30)->nullable();
            $table->string('location', 120)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_version', 16)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('updated_at');
            $table->index(['last_name', 'first_name']);
        });

        Schema::create('member_ministry', function (Blueprint $table) {
            $table->foreignUuid('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ministry_id')->constrained()->cascadeOnDelete();
            $table->primary(['member_id', 'ministry_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_ministry');
        Schema::dropIfExists('members');
        Schema::dropIfExists('ministries');
    }
};
