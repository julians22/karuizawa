<?php

use App\Http\Controllers\Crew\DashboardController;
use App\Http\Controllers\Crew\IncomingOnlineOrderController;
use Tabuna\Breadcrumbs\Trail;

Route::get('/', [DashboardController::class, 'incoming'])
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
    Route::post('orders/{order}/process', [IncomingOnlineOrderController::class, 'process'])->name('process');
});
