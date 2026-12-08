<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gives every audit entry its context: the outcome, the module it belongs to, the record it touched,
     * what changed, the actor's role at that moment and the browser that sent the request.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('status', 12)->default('success')->index();
            $table->string('module', 24)->nullable()->index();
            $table->string('user_role', 32)->nullable();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 160)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->index(['subject_type', 'subject_id']);
        });

        // Existing entries: derive the module from the action's prefix, mark refused sign-ins and keep the actor's current role.
        $modules = [
            'auth' => 'auth', 'access' => 'auth', 'user' => 'user', 'profile' => 'user', 'chapter' => 'chapter',
            'event' => 'event', 'registration' => 'registration', 'pass' => 'registration', 'material' => 'document',
            'certificate' => 'document', 'checkin' => 'checkin', 'report' => 'report', 'audit' => 'system',
        ];
        foreach ($modules as $prefix => $module) {
            DB::table('audit_logs')->where('action', 'like', $prefix.'.%')->update(['module' => $module]);
        }
        DB::table('audit_logs')->where('action', 'auth.login_failed')->update(['status' => 'failed']);
        DB::table('audit_logs')->where('action', 'auth.login_blocked')->update(['status' => 'denied']);
        DB::table('audit_logs')->whereNotNull('user_id')->update([
            'user_role' => DB::table('users')->select('role')->whereColumn('users.id', 'audit_logs.user_id')->limit(1),
        ]);
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropIndex(['status']);
            $table->dropIndex(['module']);
            $table->dropColumn(['status', 'module', 'user_role', 'subject_type', 'subject_id', 'subject_label', 'old_values', 'new_values', 'user_agent']);
        });
    }
};
