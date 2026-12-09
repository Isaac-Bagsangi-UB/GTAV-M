<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A speaker's session gets its own time slot, room, organiser instructions and a deadline for slides; materials a
     * speaker uploads are reviewed before attendees see them. Existing materials count as already approved.
     */
    public function up(): void
    {
        Schema::table('event_speaker', function (Blueprint $table) {
            $table->timestamp('session_starts_at')->nullable()->after('topic');
            $table->timestamp('session_ends_at')->nullable()->after('session_starts_at');
            $table->string('room', 120)->nullable()->after('session_ends_at');
            $table->text('instructions')->nullable()->after('room');
            $table->timestamp('materials_due_at')->nullable()->after('instructions');
            $table->timestamp('materials_reminded_at')->nullable()->after('materials_due_at');
        });

        Schema::table('materials', function (Blueprint $table) {
            $table->string('status', 20)->default('approved')->after('size');
            $table->foreignId('reviewed_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 500)->nullable()->after('reviewed_at');

            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $table->dropIndex(['event_id', 'status']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['status', 'reviewed_at', 'review_note']);
        });

        Schema::table('event_speaker', function (Blueprint $table) {
            $table->dropColumn(['session_starts_at', 'session_ends_at', 'room', 'instructions', 'materials_due_at', 'materials_reminded_at']);
        });
    }
};
