<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chapter lifecycle (active, inactive, archived) and referential integrity for chapters.
 *
 * Events and user accounts used to be removed or silently unassigned when their chapter was deleted
 * (ON DELETE CASCADE / SET NULL). Both now restrict, so the database itself refuses to delete a chapter
 * that anything still points at, whatever the application does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->index();
            $table->string('status_reason', 1000)->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['chapter_id']);
            $table->foreign('chapter_id')->references('id')->on('chapters')->restrictOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['chapter_id']);
            $table->foreign('chapter_id')->references('id')->on('chapters')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['chapter_id']);
            $table->foreign('chapter_id')->references('id')->on('chapters')->nullOnDelete();
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign(['chapter_id']);
            $table->foreign('chapter_id')->references('id')->on('chapters')->cascadeOnDelete();
        });

        Schema::table('chapters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('status_changed_by');
            $table->dropColumn(['status_reason', 'status_changed_at']);
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};
