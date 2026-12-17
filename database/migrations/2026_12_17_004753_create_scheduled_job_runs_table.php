<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The latest run of each scheduled job (ScheduledJob), for the super
     * admin's dashboard and for deciding which daily job is due again: one row
     * per job, overwritten by every run, so the table never grows.
     *
     * `command` is unique across soft-deleted rows too, so a run reuses a
     * soft-deleted row rather than adding a second one.
     */
    public function up(): void
    {
        Schema::create('scheduled_job_runs', function (Blueprint $table) {
            $table->id();

            $table->string('command', 64)->unique();
            // ScheduledJobTrigger: run by hand, or automatically.
            $table->unsignedTinyInteger('trigger');
            $table->unsignedSmallInteger('exit_code');
            // The command's last line of output, e.g. "Completed 3 booking(s)."
            $table->string('summary', 500)->nullable();
            $table->dateTime('finished_at');

            // The super admin who pressed Run now; none for an automatic run.
            // Bare column with no foreign key, like every other actor column.
            $table->foreignId('ran_by')->nullable()->index();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scheduled_job_runs');
    }
};
