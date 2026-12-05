<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a listing asks the guest when they book it (CP-10, the capstone's
     * `attributes` and `item_attributes`), typed this time: the capstone kept
     * a free-text type and a name, and checked nothing (the untyped EAV of
     * defect 6). A question has a type, may be required, and a choice
     * question carries its list of choices.
     *
     * Defined on the listing itself rather than in an agency-wide library
     * (user, 2026-12-05). Questions follow their listing: changed only while
     * it is a draft or was rejected. Soft-deleted like every project table;
     * answers already given keep their own copy of the wording.
     */
    public function up(): void
    {
        Schema::create('booking_questions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('item_id')->constrained()->cascadeOnDelete();

            // The order the guest is asked in.
            $table->unsignedSmallInteger('sequence');

            $table->string('label');

            // BookingQuestionType.
            $table->unsignedTinyInteger('question_type');

            $table->boolean('is_required')->default(false);

            // A choice question's choices, as a JSON list of strings; null
            // for every other type.
            $table->json('choices')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['item_id', 'sequence']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_questions');
    }
};
