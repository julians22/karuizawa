<?php

use App\Http\Controllers\Crew\DashboardController;
use App\Http\Controllers\Crew\IncomingOnlineOrderController;
use App\Http\Controllers\Frontend\HomeController;
use Tabuna\Breadcrumbs\Trail;

Route::get('/', [HomeController::class, 'index'])
    ->name('index')
    ->breadcrumbs(function (Trail $trail) {
        $trail->push(__('Home'), route('frontend.index'));
    });

Route::get('dashboard', [DashboardController::class, 'index'])
    ->name('dashboard')
    ->breadcrumbs(function (Trail $trail) {
        $trail->parent('frontend.index')
            ->push(__('Dashboard'), route('frontend.dashboard'));
    });

Route::get('target', [DashboardController::class, 'target'])
    ->name('target')
    ->breadcrumbs(function (Trail $trail) {
        $trail->parent('frontend.index')
            ->push(__('Target'), route('frontend.target'));
    });

Route::prefix('incoming-online-orders')->name('incoming-online.')->group(function () {
    Route::get('/', [IncomingOnlineOrderController::class, 'index'])->name('index');
    Route::get('count', [IncomingOnlineOrderController::class, 'count'])->name('count');
    Route::post('orders/{order}/claim', [IncomingOnlineOrderController::class, 'claim'])->name('claim');
    Route::get('batches', [IncomingOnlineOrderController::class, 'batches'])->name('batches');
    Route::post('batches', [IncomingOnlineOrderController::class, 'createBatch'])->name('create-batch');
    Route::get('batches/{batch}', [IncomingOnlineOrderController::class, 'showBatch'])->name('batch');
    Route::post('batches/{batch}/labels', [IncomingOnlineOrderController::class, 'retryLabels'])->name('retry-labels');
    Route::post('batches/{batch}/recover', [IncomingOnlineOrderController::class, 'recoverBatch'])->name('recover');
    Route::get('batches/{batch}/print', [IncomingOnlineOrderController::class, 'print'])->name('print');
});
