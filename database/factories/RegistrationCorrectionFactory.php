<?php

namespace Database\Factories;

use App\Models\Registration;
use App\Models\RegistrationCorrection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RegistrationCorrection>
 */
class RegistrationCorrectionFactory extends Factory
{
    /**
     * A corrected payment amount.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registration_id' => Registration::factory(),
            'kind' => RegistrationCorrection::PAYMENT,
            'old' => ['amount_paid' => '150.00'],
            'new' => ['amount_paid' => '120.00'],
            'reason' => 'The bank statement shows a lower amount than was recorded.',
            'corrected_by' => User::factory()->admin(),
        ];
    }

    /**
     * A missed scan recorded by hand.
     */
    public function attendance(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => RegistrationCorrection::ATTENDANCE,
            'old' => ['checked_in_at' => null],
            'new' => ['checked_in_at' => now()->subHour()->toDateTimeString()],
            'reason' => 'The scanner was offline at the side door.',
        ]);
    }
}
