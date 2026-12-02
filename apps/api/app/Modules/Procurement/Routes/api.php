<?php

use App\Modules\Identity\Http\Middleware\EnsureIdentity;
use App\Modules\Identity\Http\Middleware\StaffOrigin;
use App\Modules\Procurement\Http\BatchController;
use App\Modules\Procurement\Http\SupplierController;
use App\Modules\Procurement\Http\VendorShipmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/suppliers')->middleware([StaffOrigin::class, 'auth:web', EnsureIdentity::class.':staff', 'can:procurement.supplier.view'])->name('procurement.supplier.')->group(function () {
    Route::get('/', [SupplierController::class, 'index'])->name('index');
    Route::get('{id}', [SupplierController::class, 'show'])->whereNumber('id')->name('show');
    Route::middleware('can:procurement.supplier.manage')->group(function () {
        Route::post('/', [SupplierController::class, 'create'])->name('create');
        Route::patch('{id}', [SupplierController::class, 'update'])->whereNumber('id')->name('update');
    });
});

Route::prefix('admin/procurement-vendor-shipments')->middleware([StaffOrigin::class, 'auth:web', EnsureIdentity::class.':staff', 'can:procurement.batch.view'])->name('procurement.shipment.')->group(function () {
    Route::get('/', [VendorShipmentController::class, 'index'])->name('index');
    Route::get('{id}/archive', [VendorShipmentController::class, 'archive'])->middleware('can:foundation.file.view')->whereNumber('id')->name('archive');
    Route::patch('{id}', [VendorShipmentController::class, 'update'])->middleware('can:procurement.batch.manage')->whereNumber('id')->name('update');
});

Route::prefix('admin/procurement-batches')->middleware([StaffOrigin::class, 'auth:web', EnsureIdentity::class.':staff', 'can:procurement.batch.view'])->name('procurement.')->group(function () {
    Route::get('/', [BatchController::class, 'index'])->name('index');
    Route::get('eligible-items', [BatchController::class, 'choices'])->middleware(['can:procurement.batch.manage', 'can:procurement.batch.create'])->name('choices');
    Route::get('{number}', [BatchController::class, 'show'])->name('show');
    Route::post('{number}/receipts', [BatchController::class, 'receipt'])->middleware('can:procurement.batch.receipt')->name('receipt');
    Route::middleware('can:procurement.batch.manage')->group(function () {
        Route::post('/', [BatchController::class, 'create'])->middleware('can:procurement.batch.create')->name('create');
        Route::patch('{number}', [BatchController::class, 'update'])->name('update');
        Route::post('{number}/stage-events', [BatchController::class, 'stage'])->middleware('can:procurement.batch.stage')->name('stage');
        Route::post('{number}/closures', [BatchController::class, 'close'])->middleware('can:procurement.batch.close')->name('close');
        Route::post('{number}/vendor-shipments', [VendorShipmentController::class, 'create'])->name('shipment.create');
    });
});
