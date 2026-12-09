<?php

namespace Database\Factories;

use App\Models\Chapter;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => User::ROLE_ATTENDEE,
            'company' => fake()->company(),
        ];
    }

    /**
     * Indicate that the user is a Global Event Administrator.
     */
    public function admin(): static
    {
        return $this->state(fn (array $attributes) => ['role' => User::ROLE_ADMIN, 'chapter_id' => null]);
    }

    /**
     * Indicate that the user is a Regional Chapter Manager of the given chapter.
     */
    public function chapterManager(Chapter $chapter): static
    {
        return $this->state(fn (array $attributes) => ['role' => User::ROLE_MANAGER, 'chapter_id' => $chapter->id]);
    }

    /**
     * Indicate that the user is Venue Gate Staff for the given chapter.
     */
    public function gateStaff(Chapter $chapter): static
    {
        return $this->state(fn (array $attributes) => ['role' => User::ROLE_GATE, 'chapter_id' => $chapter->id]);
    }

    /**
     * Indicate that the user is Venue Gate Staff assigned to scan tickets at the given event.
     */
    public function gateStaffAt(Event $event): static
    {
        return $this->gateStaff($event->chapter)
            ->afterCreating(fn (User $user) => $event->staff()->attach($user->id, ['assigned_by' => $user->id]));
    }

    /**
     * Indicate that the user is a Guest Speaker.
     */
    public function speaker(): static
    {
        return $this->state(fn (array $attributes) => ['role' => User::ROLE_SPEAKER]);
    }

    /**
     * Indicate that an administrator has deactivated the account.
     */
    public function deactivated(): static
    {
        return $this->state(fn (array $attributes) => ['deactivated_at' => now()]);
    }

    /**
     * Indicate that an administrator has suspended the account, with a reason.
     */
    public function suspended(string $reason = 'Under review after a payment dispute'): static
    {
        return $this->state(fn (array $attributes) => ['suspended_at' => now(), 'status_reason' => $reason]);
    }

    /**
     * An account from the old invitation flow whose owner never chose a password.
     */
    public function pendingVerification(): static
    {
        return $this->state(fn (array $attributes) => ['invited_at' => now()->subDay(), 'email_verified_at' => null]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
