<?php

namespace Database\Factories;

use App\Models\Chapter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Chapter>
 */
class ChapterFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->city().' Chapter',
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'region' => fake()->country(),
        ];
    }

    /** Temporarily disabled: keeps its events, takes on no new work. */
    public function inactive(): static
    {
        return $this->state(fn () => ['status' => Chapter::INACTIVE, 'status_reason' => 'Paused while the regional board is re-elected.', 'status_changed_at' => now()]);
    }

    /** Kept for the record, read-only. */
    public function archived(): static
    {
        return $this->state(fn () => ['status' => Chapter::ARCHIVED, 'status_reason' => 'Merged into the neighbouring chapter.', 'status_changed_at' => now()]);
    }
}
