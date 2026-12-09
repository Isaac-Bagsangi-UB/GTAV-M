<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\SpeakerProposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpeakerProposal>
 */
class SpeakerProposalFactory extends Factory
{
    /**
     * Define the model's default state: a pending proposal from a guest speaker for an event taking proposals.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_id' => Event::factory()->acceptingSpeakerProposals(),
            'user_id' => User::factory()->speaker(),
            'topic' => fake()->sentence(5),
            'summary' => fake()->paragraph(),
            'experience' => fake()->sentence(12),
            'link' => null,
            'status' => SpeakerProposal::PENDING,
        ];
    }

    public function withdrawn(): static
    {
        return $this->state(fn (array $attributes) => ['status' => SpeakerProposal::WITHDRAWN]);
    }
}
