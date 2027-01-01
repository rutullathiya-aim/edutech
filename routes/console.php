<?php

use App\Support\Spreadsheet;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static function (): void {
    Spreadsheet::pruneExpiredTempFiles();
})
    ->name('prune-spreadsheet-temp-files')
    ->hourly()
    ->withoutOverlapping();
