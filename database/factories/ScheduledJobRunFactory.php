<?php

namespace Database\Factories;

use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobTrigger;
use App\Models\ScheduledJobRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledJobRun>
 */
class ScheduledJobRunFactory extends Factory
{
    /**
     * Define the model's default state: a successful automatic run that just
     * finished.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'command' => fake()->randomElement(ScheduledJob::cases()),
            'trigger' => ScheduledJobTrigger::Automatic,
            'exit_code' => 0,
            'summary' => 'Done.',
            'finished_at' => now(),
        ];
    }
}
