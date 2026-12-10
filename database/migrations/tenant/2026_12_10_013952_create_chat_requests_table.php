<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A customer asking to chat with one of the agency's staff (CP-16). The
     * messages themselves live in Firestore under `chats/{public_id}`; this is
     * who asked, who took it, and where it stands.
     *
     * `open_for_customer_id` holds the customer's id while the chat is
     * waiting or active and is cleared when it ends, so its unique index
     * allows each customer one open chat at a time whatever the database:
     * a row lock would not hold on SQLite (ROADMAP F1).
     */
    public function up(): void
    {
        Schema::create('chat_requests', function (Blueprint $table) {
            $table->id();

            // The id the app and Firestore know the chat by; the row id stays inside the agency.
            $table->uuid('public_id')->unique();

            // Central users, so not real foreign keys.
            $table->foreignId('customer_id')->index();
            $table->unsignedBigInteger('open_for_customer_id')->nullable()->unique();

            $table->text('opening_message');
            $table->unsignedTinyInteger('status');

            $table->unsignedBigInteger('accepted_by')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_requests');
    }
};
