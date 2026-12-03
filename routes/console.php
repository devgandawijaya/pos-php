<?php

use App\Services\Qris\QrisPaymentService;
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

Artisan::command('qris:expire-pending', function (QrisPaymentService $qrisPaymentService) {
    $count = $qrisPaymentService->expireOverduePendingTransactions();
    $this->info("Expired {$count} overdue pending QRIS transaction(s).");
})->purpose('Expire overdue pending Dynamic QRIS transactions and cancel unpaid orders');

Schedule::command('subscriptions:expire-overdue')->hourly();
Schedule::command('qris:expire-pending')->everyFiveMinutes();
