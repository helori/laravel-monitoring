<?php

use Helori\LaravelMonitoring\Http\Controllers\MonitoringController;
use Helori\LaravelMonitoring\Http\Middleware\AuthenticateToken;
use Illuminate\Support\Facades\Route;

Route::prefix(config('monitoring.api.prefix'))
    ->middleware(array_merge([AuthenticateToken::class], (array) config('monitoring.api.middleware')))
    ->name('monitoring.')
    ->group(function(){
        Route::get('latest', [MonitoringController::class, 'latest'])->name('latest');
        Route::get('series', [MonitoringController::class, 'series'])->name('series');
        Route::get('sizes', [MonitoringController::class, 'sizes'])->name('sizes');
        Route::get('overview', [MonitoringController::class, 'overview'])->name('overview');
    });
