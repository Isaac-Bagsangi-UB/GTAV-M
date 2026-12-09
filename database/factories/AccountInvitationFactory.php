<?php

namespace Database\Factories;

use App\Models\AccountInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A pending invitation to attend (no chapter needed) with a working link. The link's plain token is not kept, so
 * tests that open the link set it with withToken().
 *
 * @extends Factory<AccountInvitation>
 */
class AccountInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $email = fake()->unique()->safeEmail();

        return [
            'email' => $email,
            'pending_email' => $email,
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'role' => User::ROLE_ATTENDEE,
            'chapter_id' => null,
            'token_hash' => AccountInvitation::hashToken(fake()->unique()->sha256()),
            'status' => AccountInvitation::PENDING,
            'expires_at' => now()->addMinutes((int) config('auth.invitations.expire')),
            'sent_count' => 1,
            'last_sent_at' => now(),
            'invited_by' => User::factory()->admin(),
        ];
    }

    /** The emailed link carries this token. */
    public function withToken(string $token): static
    {
        return $this->state(fn () => ['token_hash' => AccountInvitation::hashToken($token)]);
    }

    /** The link ran out without being used. */
    public function lapsed(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subMinute(), 'last_sent_at' => now()->subDays(4)]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => ['status' => AccountInvitation::CANCELLED, 'pending_email' => null, 'token_hash' => null, 'closed_at' => now()]);
    }
}
