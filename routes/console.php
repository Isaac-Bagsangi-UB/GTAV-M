<?php

use App\Models\AuditLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Audit log retention: entries older than config('audit.retention_days') are removed once a day.
Schedule::command('model:prune', ['--model' => [AuditLog::class]])->daily();

// Event lifecycle: record registration opening and closing, events starting and ending, as their dates pass.
Schedule::command('events:sync-phases')->everyMinute()->withoutOverlapping();
