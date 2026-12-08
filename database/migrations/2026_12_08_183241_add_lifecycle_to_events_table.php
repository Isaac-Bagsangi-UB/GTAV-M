<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The event lifecycle.
     *
     * The existing status column keeps the decision people make: draft, published, unpublished or cancelled.
     * These columns record when (and why) those decisions were taken. The time-driven stage (opens soon, open,
     * closed, ongoing, completed) is always worked out from the dates; recorded_phase only remembers the stage last seen,
     * so the scheduler can log each automatic transition once.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dateTime('published_at')->nullable();
            $table->dateTime('registration_closed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->dateTime('archived_at')->nullable();
            $table->string('recorded_phase', 24)->nullable()->index();
        });

        DB::table('events')->where('status', '!=', 'draft')->update(['published_at' => DB::raw('created_at')]);
        DB::table('events')->where('status', 'cancelled')->update([
            'cancelled_at' => DB::raw('updated_at'),
            'cancellation_reason' => 'Cancelled before cancellation reasons were recorded.',
        ]);
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropIndex(['recorded_phase']);
            $table->dropColumn(['published_at', 'registration_closed_at', 'cancelled_at', 'cancellation_reason', 'archived_at', 'recorded_phase']);
        });
    }
};
