<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 120)->nullable();
            $table->string('last_name', 120)->nullable();
        });

        DB::table('users')->select('id', 'name')->orderBy('id')->chunkById(500, function (Collection $users): void {
            foreach ($users as $user) {
                $parts = preg_split('/\s+/u', trim((string) $user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $lastName = count($parts) > 1 ? array_pop($parts) : null;
                $firstName = implode(' ', $parts);

                DB::table('users')->where('id', $user->id)->update([
                    'first_name' => $firstName !== '' ? $firstName : (string) $user->name,
                    'last_name' => $lastName,
                ]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 120)->nullable(false)->change();
            $table->dropColumn('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('name')->nullable();
        });

        DB::table('users')->select('id', 'first_name', 'last_name')->orderBy('id')->chunkById(500, function (Collection $users): void {
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->update([
                    'name' => trim((string) $user->first_name.' '.(string) $user->last_name),
                ]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
            $table->dropColumn(['first_name', 'last_name']);
        });
    }
};
