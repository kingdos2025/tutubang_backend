<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Services\BillingService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('billing:maintenance', function () {
    $billing = app(BillingService::class);
    $released = $billing->releaseStaleHolds();
    $expiredUsers = $billing->expireAllCoins();
    $this->info("released stale holds: {$released}; expired coin users: {$expiredUsers}");
})->purpose('Release stale AI billing holds and expire coin lots');
