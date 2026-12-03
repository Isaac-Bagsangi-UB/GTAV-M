<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chapters')) {
            if (! Schema::hasColumn('chapters', 'code')) {
                Schema::table('chapters', function (Blueprint $table) {
                    $table->string('code', 8)->nullable()->unique();
                });
            }

            if (! Schema::hasColumn('chapters', 'region')) {
                Schema::table('chapters', function (Blueprint $table) {
                    $table->string('region')->nullable();
                });
            }

            $chapterColumns = ['id', 'code', 'region'];
            if (Schema::hasColumn('chapters', 'location')) {
                $chapterColumns[] = 'location';
            }

            DB::table('chapters')->select($chapterColumns)->orderBy('id')->chunkById(500, function ($chapters): void {
                foreach ($chapters as $chapter) {
                    $updates = [];

                    if (! $chapter->code) {
                        $updates['code'] = 'L'.substr(str_pad((string) $chapter->id, 7, '0', STR_PAD_LEFT), -7);
                    }

                    if (! $chapter->region) {
                        $region = trim((string) ($chapter->location ?? ''));
                        $updates['region'] = $region === '' ? 'Unassigned' : Str::limit($region, 120, '');
                    }

                    if ($updates !== []) {
                        DB::table('chapters')->where('id', $chapter->id)->update($updates);
                    }
                }
            });

            Schema::table('chapters', function (Blueprint $table) {
                $table->string('code', 8)->nullable(false)->change();
                $table->string('region')->nullable(false)->change();
            });
        }

        if (Schema::hasTable('events')) {
            if (! Schema::hasColumn('events', 'title')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->string('title')->nullable();
                });
            }

            if (! Schema::hasColumn('events', 'city')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->string('city')->nullable();
                });
            }

            if (! Schema::hasColumn('events', 'parent_id')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->foreignId('parent_id')->nullable()->constrained('events')->cascadeOnDelete();
                });
            }

            if (! Schema::hasColumn('events', 'registration_opens_at')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->dateTime('registration_opens_at')->nullable();
                });
            }

            if (! Schema::hasColumn('events', 'registration_closes_at')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->dateTime('registration_closes_at')->nullable();
                });
            }

            if (! Schema::hasColumn('events', 'status')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->string('status', 20)->default('published');
                });
            }

            if (Schema::hasColumn('events', 'name') && Schema::hasColumn('events', 'title')) {
                DB::table('events')->whereNull('title')->update(['title' => DB::raw('name')]);
                Schema::table('events', function (Blueprint $table) {
                    $table->string('name')->nullable()->change();
                });
            }

            if (Schema::hasColumn('events', 'registration_cutoff') && Schema::hasColumn('events', 'registration_closes_at')) {
                DB::table('events')->whereNull('registration_closes_at')->update([
                    'registration_closes_at' => DB::raw('registration_cutoff'),
                ]);
                Schema::table('events', function (Blueprint $table) {
                    $table->dateTime('registration_cutoff')->nullable()->change();
                });
            }

            if (Schema::hasColumn('events', 'registration_opens_at') && Schema::hasColumn('events', 'created_at')) {
                DB::table('events')->whereNull('registration_opens_at')->update([
                    'registration_opens_at' => DB::raw('COALESCE(created_at, starts_at)'),
                ]);
            }

            if (Schema::hasColumn('events', 'created_by')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->unsignedBigInteger('created_by')->nullable()->change();
                });
            }

            if (Schema::hasColumn('events', 'chapter_id') && Schema::hasColumn('events', 'status')
                && ! Schema::hasIndex('events', ['chapter_id', 'status'])) {
                Schema::table('events', function (Blueprint $table) {
                    $table->index(['chapter_id', 'status']);
                });
            }

            if (Schema::hasColumn('events', 'starts_at') && ! Schema::hasIndex('events', ['starts_at'])) {
                Schema::table('events', function (Blueprint $table) {
                    $table->index('starts_at');
                });
            }
        }

        if (Schema::hasTable('registrations')) {
            if (! Schema::hasColumn('registrations', 'reference_code')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->string('reference_code', 16)->nullable()->unique();
                });
            }

            if (! Schema::hasColumn('registrations', 'qr_token')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->string('qr_token', 64)->nullable()->unique();
                });
            }

            if (! Schema::hasColumn('registrations', 'status')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->string('status', 20)->default('confirmed');
                });
            }

            if (! Schema::hasColumn('registrations', 'amount_paid')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->decimal('amount_paid', 10, 2)->default(0);
                });
            }

            if (! Schema::hasColumn('registrations', 'checked_in_at')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->dateTime('checked_in_at')->nullable();
                });
            }

            if (! Schema::hasColumn('registrations', 'cancelled_at')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->dateTime('cancelled_at')->nullable();
                });
            }

            if (Schema::hasColumn('registrations', 'ticket_code') && Schema::hasColumn('registrations', 'reference_code')) {
                DB::table('registrations')->select('id', 'ticket_code', 'reference_code')
                    ->whereNull('reference_code')->orderBy('id')->chunkById(500, function ($registrations): void {
                        foreach ($registrations as $registration) {
                            DB::table('registrations')->where('id', $registration->id)->update([
                                'reference_code' => $registration->ticket_code ?: 'LEG-'.$registration->id,
                            ]);
                        }
                    });

                Schema::table('registrations', function (Blueprint $table) {
                    $table->string('ticket_code')->nullable()->change();
                });
            }

            if (Schema::hasColumn('registrations', 'qr_token')) {
                DB::table('registrations')->select('id')->whereNull('qr_token')->orderBy('id')
                    ->chunkById(500, function ($registrations): void {
                        foreach ($registrations as $registration) {
                            DB::table('registrations')->where('id', $registration->id)->update([
                                'qr_token' => Str::random(48),
                            ]);
                        }
                    });
            }

            if (Schema::hasColumn('registrations', 'event_id') && Schema::hasColumn('registrations', 'status')
                && ! Schema::hasIndex('registrations', ['event_id', 'status'])) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->index(['event_id', 'status']);
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('chapters')) {
            Schema::table('chapters', function (Blueprint $table) {
                $table->dropUnique(['code']);
                $table->dropColumn(['code', 'region']);
            });
        }

        if (Schema::hasTable('events')) {
            if (Schema::hasColumn('events', 'parent_id')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->dropForeign(['parent_id']);
                });
            }

            Schema::table('events', function (Blueprint $table) {
                $table->dropIndex(['chapter_id', 'status']);
                $table->dropIndex(['starts_at']);
                $table->dropColumn([
                    'title',
                    'city',
                    'parent_id',
                    'registration_opens_at',
                    'registration_closes_at',
                    'status',
                ]);
            });

            if (Schema::hasColumn('events', 'name')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->string('name')->nullable(false)->change();
                });
            }

            if (Schema::hasColumn('events', 'registration_cutoff')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->dateTime('registration_cutoff')->nullable(false)->change();
                });
            }

            if (Schema::hasColumn('events', 'created_by')) {
                Schema::table('events', function (Blueprint $table) {
                    $table->unsignedBigInteger('created_by')->nullable(false)->change();
                });
            }
        }

        if (Schema::hasTable('registrations')) {
            Schema::table('registrations', function (Blueprint $table) {
                $table->dropUnique(['reference_code']);
                $table->dropUnique(['qr_token']);
                $table->dropIndex(['event_id', 'status']);
                $table->dropColumn([
                    'reference_code',
                    'qr_token',
                    'status',
                    'amount_paid',
                    'checked_in_at',
                    'cancelled_at',
                ]);
            });

            if (Schema::hasColumn('registrations', 'ticket_code')) {
                Schema::table('registrations', function (Blueprint $table) {
                    $table->string('ticket_code')->nullable(false)->change();
                });
            }
        }
    }
};
