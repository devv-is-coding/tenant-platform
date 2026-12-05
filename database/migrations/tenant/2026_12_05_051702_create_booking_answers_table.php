<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The guest's answers to a listing's booking questions (CP-10, the
     * capstone's `invoice_attributes`), one row per question per booking line.
     *
     * Kept on the line rather than the booking, since one booking can hold
     * several listings, each with its own questions. The question's wording
     * and type are copied in, like the line's own snapshot of the listing, so
     * an answer reads the same after its question is reworded or deleted;
     * `booking_question_id` still links back while the question exists.
     * The value is text, normalized by its type (BookingQuestionType).
     */
    public function up(): void
    {
        Schema::create('booking_answers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('booking_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_question_id')->nullable()->constrained()->nullOnDelete();

            $table->string('question_label');
            $table->unsignedTinyInteger('question_type');

            $table->text('value');

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['booking_line_id', 'booking_question_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_answers');
    }
};
