<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('registrations') || ! Schema::hasColumn('registrations', 'registered_at')) {
            return;
        }

        Schema::table('registrations', function (Blueprint $table) {
            $table->timestamp('registered_at')->useCurrent()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('registrations') || ! Schema::hasColumn('registrations', 'registered_at')) {
            return;
        }

        Schema::table('registrations', function (Blueprint $table) {
            $table->timestamp('registered_at')->nullable(false)->change();
        });
    }
};
