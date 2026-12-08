<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment verification and refunds for registrations.
 *
 * The payment columns added in November (payment_method, payment_status, paid_at, verified_by, rejected_at,
 * rejected_by, rejection_reason) were never used: every registration was recorded as paid on the spot, while
 * payment_status kept its column default of "pending". They now carry the verification flow, so this migration
 * backfills them with what actually happened, and adds the attendee's payment reference and the refund fields.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->string('payment_reference', 120)->nullable();
            $table->string('refund_status', 20)->nullable()->index();
            $table->string('refund_reason', 1000)->nullable();
            $table->timestamp('refund_requested_at')->nullable();
            $table->decimal('refund_amount', 10, 2)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->foreignId('refund_processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('refund_note', 1000)->nullable();
        });

        // Paid registrations made before verification existed were paid on the spot: record them as verified.
        DB::table('registrations')->where('amount_paid', '>', 0)->update([
            'payment_status' => 'verified',
            'paid_at' => DB::raw('coalesce(paid_at, created_at)'),
        ]);
        DB::table('registrations')->where(fn ($q) => $q->whereNull('amount_paid')->orWhere('amount_paid', '<=', 0))->update([
            'payment_status' => 'not_required',
        ]);
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('refund_processed_by');
            $table->dropIndex(['refund_status']);
            $table->dropColumn([
                'payment_reference', 'refund_status', 'refund_reason', 'refund_requested_at',
                'refund_amount', 'refunded_at', 'refund_note',
            ]);
        });
    }
};
