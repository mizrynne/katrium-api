<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Broadcast;
use App\Http\Controllers\Auth\GoogleAuthController;
use Spatie\Permission\Middleware\PermissionMiddleware;
use App\Http\Controllers\Api\V1\AccessCatalogController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\PropertyController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\UnitQuoteController;
use App\Http\Controllers\Api\V1\GuestController;
use App\Http\Controllers\Api\V1\GuestViolationController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\Beds24WebhookController;
use App\Http\Controllers\Api\V1\TransactionCategoryController;
use App\Http\Controllers\Api\V1\FinancialRuleController;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\FinancialSummaryController;
use App\Http\Controllers\Api\V1\LedgerGenerationController;
use App\Http\Controllers\Api\V1\StatementController;
use App\Http\Controllers\Api\V1\ParkingRentalController;
use App\Http\Controllers\Api\V1\ParkingSlotController;

Route::prefix('v1')->group(function () {
    Route::prefix('auth/google')->middleware('throttle:auth')->group(function () {
        Route::get('redirect', [GoogleAuthController::class, 'redirectToGoogle']);
        Route::get('callback', [GoogleAuthController::class, 'handleGoogleCallback']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('auth/me', [GoogleAuthController::class, 'me']);
        Route::post('auth/logout', [GoogleAuthController::class, 'logout']);

        Route::get('access-catalog', AccessCatalogController::class)->middleware(PermissionMiddleware::using('manage:users'));
        Route::apiResource('users', UserController::class)->middleware(PermissionMiddleware::using('manage:users'));
        Route::patch('users/{user}/deactivate', [UserController::class, 'deactivate'])->middleware(PermissionMiddleware::using('manage:users'));
        Route::patch('users/{user}/reactivate', [UserController::class, 'reactivate'])->middleware(PermissionMiddleware::using('manage:users'));

        Route::controller(PropertyController::class)->prefix('properties')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:units'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:property'));
            Route::get('{property}', 'show')->whereNumber('property')->middleware(PermissionMiddleware::using('view:units'));
            Route::match(['put', 'patch'], '{property}', 'update')->whereNumber('property')->middleware(PermissionMiddleware::using('manage:property'));
            Route::delete('{property}', 'destroy')->whereNumber('property')->middleware(PermissionMiddleware::using('manage:property'));
        });

        Route::get('units/{unit}/quote', UnitQuoteController::class)->whereNumber('unit')->middleware(PermissionMiddleware::using('manage:bookings'));

        Route::controller(UnitController::class)->prefix('units')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:units'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:units'));
            Route::get('{unit}', 'show')->whereNumber('unit')->middleware(PermissionMiddleware::using('view:units'));
            Route::match(['put', 'patch'], '{unit}', 'update')->whereNumber('unit')->middleware(PermissionMiddleware::using('manage:units'));
            Route::delete('{unit}', 'destroy')->whereNumber('unit')->middleware(PermissionMiddleware::using('manage:units'));
        });

        Route::controller(GuestController::class)->prefix('guests')->group(function (): void {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('manage:guests|view:bookings'));
            Route::get('{guest}', 'show')->whereNumber('guest')->middleware(PermissionMiddleware::using('manage:guests|view:bookings'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:guests'));
            Route::match(['put', 'patch'], '{guest}', 'update')->whereNumber('guest')->middleware(PermissionMiddleware::using('manage:guests'));
        });

        Route::controller(GuestViolationController::class)->prefix('guests')->group(function (): void {
            Route::get('{guest}/violations', 'index')->whereNumber('guest')->middleware(PermissionMiddleware::using('manage:guests'));
            Route::post('{guest}/violations', 'store')->whereNumber('guest')->middleware(PermissionMiddleware::using('manage:guests'));
        });

        Route::controller(BookingController::class)->prefix('bookings')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:bookings|manage:bookings'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:bookings'));
            Route::get('{booking}', 'show')->whereNumber('booking')->middleware(PermissionMiddleware::using('view:bookings|manage:bookings'));
            Route::match(['put', 'patch'], '{booking}', 'update')->whereNumber('booking')->middleware(PermissionMiddleware::using('manage:bookings'));
            Route::delete('{booking}', 'destroy')->whereNumber('booking')->middleware(PermissionMiddleware::using('manage:bookings'));
        });

        Route::controller(TransactionCategoryController::class)->prefix('transaction-categories')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::match(['put', 'patch'], '{category}', 'update')->whereNumber('category')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::delete('{category}', 'destroy')->whereNumber('category')->middleware(PermissionMiddleware::using('manage:financials'));
        });

        Route::controller(FinancialRuleController::class)->prefix('financial-rules')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::get('resolved', 'resolved')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::get('{rule}', 'show')->whereNumber('rule')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::match(['put', 'patch'], '{rule}', 'update')->whereNumber('rule')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::delete('{rule}', 'destroy')->whereNumber('rule')->middleware(PermissionMiddleware::using('manage:financials'));
        });

        Route::controller(LedgerController::class)->prefix('ledger')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:financials|manage:financials'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::post('bulk', 'bulk')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::get('{entry}', 'show')->whereNumber('entry')->middleware(PermissionMiddleware::using('view:financials|manage:financials'));
            Route::match(['put', 'patch'], '{entry}', 'update')->whereNumber('entry')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::delete('{entry}', 'destroy')->whereNumber('entry')->middleware(PermissionMiddleware::using('manage:financials'));
        });

        Route::post('ledger/generate-monthly', LedgerGenerationController::class)->middleware(PermissionMiddleware::using('manage:financials'));

        Route::get('financial/summary', FinancialSummaryController::class)->middleware(PermissionMiddleware::using('view:financials|manage:financials'));

        Route::controller(StatementController::class)->prefix('statements')->group(function () {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:financials|manage:financials'));
            Route::post('generate', 'generate')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::post('approve-batch', 'approveBatch')->middleware(PermissionMiddleware::using('approve:financials'));
            Route::post('send', 'send')->middleware(PermissionMiddleware::using('approve:financials'));
            Route::get('{statement}', 'show')->whereNumber('statement')->middleware(PermissionMiddleware::using('view:financials|manage:financials'));
            Route::get('{statement}/pdf-url', 'pdfUrl')->whereNumber('statement')->middleware(PermissionMiddleware::using('view:financials|manage:financials'));
            Route::post('{statement}/approve', 'approve')->whereNumber('statement')->middleware(PermissionMiddleware::using('approve:financials'));
            Route::post('{statement}/reopen', 'reopen')->whereNumber('statement')->middleware(PermissionMiddleware::using('approve:financials'));
        });

        Route::controller(ParkingSlotController::class)->prefix('parking-slots')->group(function (): void {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:units|view:bookings|manage:bookings|view:financials|manage:financials'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:units'));
            Route::post('generate-dues', 'generateDues')->middleware(PermissionMiddleware::using('manage:financials'));
            Route::get('{parkingSlot}', 'show')->whereNumber('parkingSlot')->middleware(PermissionMiddleware::using('view:units|view:bookings|manage:bookings|view:financials|manage:financials'));
            Route::match(['put', 'patch'], '{parkingSlot}', 'update')->whereNumber('parkingSlot')->middleware(PermissionMiddleware::using('manage:units'));
            Route::delete('{parkingSlot}', 'destroy')->whereNumber('parkingSlot')->middleware(PermissionMiddleware::using('manage:units'));
        });

        Route::controller(ParkingRentalController::class)->prefix('parking-rentals')->group(function (): void {
            Route::get('/', 'index')->middleware(PermissionMiddleware::using('view:bookings|manage:bookings|view:financials|manage:financials'));
            Route::post('/', 'store')->middleware(PermissionMiddleware::using('manage:bookings'));
            Route::get('{parkingRental}', 'show')->whereNumber('parkingRental')->middleware(PermissionMiddleware::using('view:bookings|manage:bookings|view:financials|manage:financials'));
            Route::match(['put', 'patch'], '{parkingRental}', 'update')->whereNumber('parkingRental')->middleware(PermissionMiddleware::using('manage:bookings'));
            Route::delete('{parkingRental}', 'destroy')->whereNumber('parkingRental')->middleware(PermissionMiddleware::using('manage:bookings'));
        });
    });

    Route::post('webhooks/beds24', Beds24WebhookController::class)->middleware('throttle:webhook')->name('webhooks.beds24');

    Broadcast::routes(['middleware' => ['auth:sanctum']]);
});