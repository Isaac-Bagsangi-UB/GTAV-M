<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partial refunds and corrections.
 *
 * refunded_amount is the money actually paid back (refund_amount stays what was asked for), so a refund can be part of
 * the payment. Refunds already processed were always for the full request and are backfilled with it.
 *
 * Confirmed tickets still marked "pending" payment (left by an earlier demo seeder) are set to what a confirmed ticket
 * means in the registration flow: verified when paid, not required when free. Without this, money on those tickets
 * would not count as received.
 *
 * registration_corrections keeps every correction an organiser or administrator makes to a payment or to attendance:
 * the values before and after, the reason and who made it. The original record is changed only through a correction,
 * and corrections are never edited or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->decimal('refunded_amount', 10, 2)->default(0)->after('refund_amount');
        });

        DB::table('registrations')->where('refund_status', 'refunded')->update(['refunded_amount' => DB::raw('COALESCE(refund_amount, amount_paid)')]);

        DB::table('registrations')->where('status', 'confirmed')->where('payment_status', 'pending')->where('amount_paid', '>', 0)
            ->update(['payment_status' => 'verified', 'paid_at' => DB::raw('COALESCE(paid_at, created_at)')]);
        DB::table('registrations')->where('status', 'confirmed')->where('payment_status', 'pending')->where('amount_paid', '<=', 0)
            ->update(['payment_status' => 'not_required']);

        Schema::create('registration_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20)->index();
            $table->json('old');
            $table->json('new');
            $table->string('reason', 500);
            $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_corrections');
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn('refunded_amount');
        });
    }
};
