<?php

use App\Modules\Identity\Http\Middleware\EnsureIdentity;
use App\Modules\Identity\Http\Middleware\StaffOrigin;
use App\Modules\Promotions\Http\CouponEditorController;
use App\Modules\Promotions\Http\PromotionDirectoryController;
use App\Modules\Promotions\Http\PromotionEditorController;
use App\Modules\Promotions\Http\PromotionTargetController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware([StaffOrigin::class, 'auth:web', EnsureIdentity::class.':staff'])->group(function () {
    Route::get('promotions', [PromotionDirectoryController::class, 'promotionList'])->middleware('can:promotions.promotion.view')->name('promotions.index');
    Route::get('promotions/{id}', [PromotionDirectoryController::class, 'promotion'])->whereNumber('id')->middleware('can:promotions.promotion.view')->name('promotions.show');
    Route::middleware(array_map(fn ($grant) => 'can:'.$grant, PromotionTargetController::GRANTS))->group(function () {
        Route::get('promotions/{id}/targets', [PromotionTargetController::class, 'show'])->whereNumber('id')->name('promotions.targets.show');
        Route::patch('promotions/{id}/targets', [PromotionTargetController::class, 'update'])->whereNumber('id')->name('promotions.targets.update');
    });
    Route::middleware(['can:promotions.promotion.view', 'can:promotions.promotion.manage'])->group(function () {
        Route::post('promotions', [PromotionEditorController::class, 'create'])->middleware('can:promotions.promotion.create')->name('promotions.create');
        Route::patch('promotions/{id}', [PromotionEditorController::class, 'update'])->whereNumber('id')->middleware('can:promotions.promotion.update')->name('promotions.update');
    });
    Route::get('coupons', [PromotionDirectoryController::class, 'couponList'])->middleware('can:promotions.coupon.view')->name('coupons.index');
    Route::get('coupons/{id}', [PromotionDirectoryController::class, 'coupon'])->whereNumber('id')->middleware('can:promotions.coupon.view')->name('coupons.show');
    Route::middleware(['can:promotions.coupon.view', 'can:promotions.coupon.manage'])->group(function () {
        Route::post('coupons', [CouponEditorController::class, 'create'])->middleware('can:promotions.coupon.create')->name('coupons.create');
        Route::patch('coupons/{id}', [CouponEditorController::class, 'update'])->whereNumber('id')->middleware('can:promotions.coupon.update')->name('coupons.update');
    });
});
