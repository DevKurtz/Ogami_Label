<?php

use App\Http\Controllers\Api\BatchController;
use App\Http\Controllers\Api\LabelController;
use App\Http\Controllers\Api\LabelDesignController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\PaymentSubmissionController;
use App\Http\Controllers\ClientMessageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/client-messages', [ClientMessageController::class, 'clientIndex']);
    Route::post('/client-messages', [ClientMessageController::class, 'clientStore'])->middleware('throttle:30,1');
    Route::post('/client-messages/auth', [ClientMessageController::class, 'clientAuth'])->middleware('throttle:30,1');
    Route::get('/payment-submissions/latest', [PaymentSubmissionController::class, 'latest']);
    Route::post('/payment-submissions', [PaymentSubmissionController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/subscription', [SubscriptionController::class, 'show']);
    Route::post('/subscription/terms', [SubscriptionController::class, 'acceptTerms']);
    Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout'])->middleware(['throttle:login', \App\Services\RequireCurrentDocumentAcceptance::class]);
    Route::get('/subscription/checkout/{attemptId}', [SubscriptionController::class, 'refreshCheckout'])->middleware(['throttle:login', \App\Services\RequireCurrentDocumentAcceptance::class]);
    Route::post('/subscription/cancel', [SubscriptionController::class, 'cancel'])->middleware(['throttle:login', \App\Services\RequireCurrentDocumentAcceptance::class]);
});

Route::middleware(['web', 'auth', \App\Services\RequireCurrentDocumentAcceptance::class])->group(function () {
    Route::put('/subscription/profile', [SubscriptionController::class, 'updateProfile']);
    Route::get('/batches', [BatchController::class, 'index'])->middleware('throttle:label-read');
    Route::get('/delete-status', [BatchController::class, 'deleteStatus'])->middleware('throttle:label-read');
    Route::post('/analyze', [BatchController::class, 'analyze'])->middleware('throttle:label-import');
    Route::post('/preview-label', [BatchController::class, 'preview'])->middleware('throttle:label-read');
    Route::get('/designs', [LabelDesignController::class, 'index'])->middleware('throttle:label-read');
    Route::post('/designs', [LabelDesignController::class, 'store'])->middleware('throttle:label-design');
    Route::delete('/designs/{design}', [LabelDesignController::class, 'destroy'])->middleware('throttle:label-design');
    Route::post('/batches', [BatchController::class, 'store'])->middleware('throttle:label-import');
    Route::get('/batches/{batch}', [BatchController::class, 'show'])->middleware('throttle:label-read');
    Route::get('/batches/{batch}/label-svgs', [LabelController::class, 'showBatch'])->middleware('throttle:label-read');
    Route::put('/batches/{batch}/template', [BatchController::class, 'updateTemplate'])->middleware('throttle:label-design');
    Route::delete('/batches/{batch}', [BatchController::class, 'destroy'])->middleware('throttle:label-delete');
    Route::get('/records/{record}', [BatchController::class, 'showRecord'])->middleware('throttle:label-read');
    Route::delete('/records/{record}', [BatchController::class, 'destroyRecord'])->middleware('throttle:label-delete');
    Route::get('/records/{record}/label.svg', [LabelController::class, 'show'])->middleware('throttle:label-read');
});

