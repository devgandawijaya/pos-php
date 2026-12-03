<?php

use App\Services\SubscriptionService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('subscriptions:expire-overdue', function (SubscriptionService $subscriptionService) {
    $count = $subscriptionService->expireOverdueSubscriptions();
    $this->info("Marked {$count} overdue subscription(s) as expired.");
})->purpose('Mark expired trial or active SaaS subscriptions as expired');

Schedule::command('subscriptions:expire-overdue')->hourly();
