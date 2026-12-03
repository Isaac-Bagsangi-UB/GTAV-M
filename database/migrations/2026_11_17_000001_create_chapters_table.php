<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chapters')) {
            return;
        }

        Schema::create('chapters', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 8)->unique();
            $table->string('region');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('chapters', 'manager_id') || Schema::hasColumn('chapters', 'location')) {
            return;
        }

        Schema::dropIfExists('chapters');
    }
};
