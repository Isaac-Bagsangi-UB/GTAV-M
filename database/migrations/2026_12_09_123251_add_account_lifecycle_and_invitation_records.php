<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Account identity and lifecycle.
     *
     *  - Email addresses are stored trimmed and in lower case, so the existing unique index on users.email also stops
     *    "Ana@x.com" and "ana@x.com" becoming two accounts. Addresses that would collide are left as they are (nothing
     *    is merged or deleted); the Possible Duplicates review lists them.
     *  - Accounts can be suspended (temporary, with a reason) as well as deactivated.
     *  - Invitations are their own records: sending one no longer creates an account. A pending invitation's address
     *    sits in pending_email, whose unique index allows one open invitation per address.
     *  - Administrators' decisions on possible duplicates are kept, so a pair marked "not a duplicate" stays settled.
     *
     * Accounts created by the old invitation flow and never set up keep their user row (status "Pending verification")
     * and get an invitation record linked to it; their old links stop working and the administrator resends them.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('deactivated_at');
            $table->string('status_reason', 500)->nullable()->after('suspended_at');
        });

        $this->normalizeEmails();

        Schema::create('account_invitations', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('pending_email')->nullable()->unique();
            $table->string('first_name', 120);
            $table->string('last_name', 120);
            $table->string('role', 40);
            $table->foreignId('chapter_id')->nullable()->constrained()->nullOnDelete();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('status', 20)->default('pending')->index();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('closed_reason', 500)->nullable();
            $table->timestamps();
            $table->index('email');
        });

        Schema::create('duplicate_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('other_user_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 20);
            $table->string('note', 1000);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'other_user_id']);
        });

        $this->moveLegacyInvitations();

        Schema::dropIfExists('account_invitation_tokens');
    }

    public function down(): void
    {
        Schema::create('account_invitation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::dropIfExists('duplicate_reviews');
        Schema::dropIfExists('account_invitations');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'status_reason']);
        });
    }

    private function normalizeEmails(): void
    {
        $users = DB::table('users')->select('id', 'email')->orderBy('id')->get();
        $taken = $users->map(fn ($user) => $user->email)->flip();

        foreach ($users as $user) {
            $normalized = mb_strtolower(trim($user->email));
            if ($normalized === $user->email || $taken->has($normalized)) {
                continue;
            }
            DB::table('users')->where('id', $user->id)->update(['email' => $normalized]);
            $taken->forget($user->email);
            $taken->put($normalized, true);
        }
    }

    private function moveLegacyInvitations(): void
    {
        $expireMinutes = 4320;
        $legacy = DB::table('users')->whereNotNull('invited_at')->whereNull('email_verified_at')->get();

        foreach ($legacy as $user) {
            DB::table('account_invitations')->insert([
                'email' => $user->email,
                'pending_email' => null,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'role' => $user->role,
                'chapter_id' => $user->chapter_id,
                'token_hash' => null,
                'status' => 'expired',
                'expires_at' => date('Y-m-d H:i:s', strtotime($user->invited_at) + $expireMinutes * 60),
                'sent_count' => 1,
                'last_sent_at' => $user->invited_at,
                'invited_by' => $user->invited_by,
                'user_id' => $user->id,
                'closed_reason' => 'The invitation system was upgraded. Resend the invitation to give a new link.',
                'created_at' => $user->invited_at,
                'updated_at' => now(),
            ]);
        }
    }
};
