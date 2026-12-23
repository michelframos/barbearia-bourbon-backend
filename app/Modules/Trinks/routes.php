<?php

use App\Modules\Trinks\Http\Controllers\TrinksWebhookController;
use App\Modules\Trinks\Http\Controllers\TrinksWebhookLogController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/trinks', TrinksWebhookController::class);

Route::middleware(['auth:sanctum', 'empresa'])->group(function () {
    Route::get('/trinks/webhook-logs', [TrinksWebhookLogController::class, 'index']);
});
