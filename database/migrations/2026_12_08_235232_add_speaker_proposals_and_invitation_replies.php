<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Speaker invitations get a reply (existing assignments count as confirmed), events can open a call for
     * speakers, and speakers' proposals are kept with the decision made on them.
     */
    public function up(): void
    {
        Schema::table('event_speaker', function (Blueprint $table) {
            $table->string('status', 20)->default('confirmed')->after('topic');
            $table->foreignId('invited_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable()->after('invited_by');
            $table->string('response_note', 500)->nullable()->after('responded_at');
        });

        Schema::table('events', function (Blueprint $table) {
            $table->boolean('speaker_proposals_open')->default(false);
            $table->timestamp('speaker_proposals_close_at')->nullable();
        });

        Schema::create('speaker_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('topic', 160);
            $table->text('summary');
            $table->text('experience')->nullable();
            $table->string('link', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('speaker_proposals');

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['speaker_proposals_open', 'speaker_proposals_close_at']);
        });

        Schema::table('event_speaker', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invited_by');
            $table->dropColumn(['status', 'responded_at', 'response_note']);
        });
    }
};
