<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('push_notification_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('target_type', 32); // all_users, topic, users
            $table->string('target_value')->nullable(); // topic name for topic based targets
            $table->json('target_user_ids')->nullable(); // selected user IDs for "users" targets
            $table->json('data')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->unsignedInteger('total_recipients')->nullable();
            $table->unsignedInteger('successful_sends')->default(0);
            $table->unsignedInteger('failed_sends')->default(0);
            $table->unsignedInteger('invalid_tokens_removed')->default(0);
            $table->string('firebase_message_id')->nullable();
            $table->text('error_summary')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('push_notification_campaigns');
    }
};
