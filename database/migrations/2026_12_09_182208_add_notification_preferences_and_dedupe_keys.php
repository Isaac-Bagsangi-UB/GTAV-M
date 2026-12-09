<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notification preferences and duplicate protection.
 *
 * users.notification_preferences holds each person's choices (sound, desktop alerts, email, muted optional
 * categories). Empty means the defaults.
 *
 * notifications.dedupe_key names the business event a notification reports, such as "event:12:cancelled". The unique
 * index lets each person receive a given business event once, even when the action is retried or a queued job runs
 * twice. Notifications without a key (most of them) are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_preferences')->nullable();
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->string('dedupe_key', 191)->nullable()->after('type');
            $table->unique(['notifiable_type', 'notifiable_id', 'dedupe_key'], 'notifications_dedupe_unique');
            $table->index(['notifiable_type', 'notifiable_id', 'created_at'], 'notifications_feed_index');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique('notifications_dedupe_unique');
            $table->dropIndex('notifications_feed_index');
            $table->dropColumn('dedupe_key');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notification_preferences');
        });
    }
};
