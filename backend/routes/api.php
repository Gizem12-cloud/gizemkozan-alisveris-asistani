<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\WidgetScriptController;
use App\Http\Controllers\WidgetHistoryController;
use App\Http\Controllers\WidgetEventController;
use App\Http\Controllers\WidgetRecommendationController;
use App\Http\Middleware\DecodeBeaconBody;

// Mağaza widget'ı (girişsiz). CORS: global WidgetCors; throttle: AppServiceProvider → widget-chat.
Route::prefix('widget')->group(function () {
    Route::post('/chat', [ChatController::class, 'widget'])->middleware(['throttle:widget-chat', 'widget.store']);
    Route::get('/widget.js', WidgetScriptController::class);
    // Sprint Bölüm 2: "Geçmiş" paneli (kimlikler gövdede, POST).
    Route::post('/history', [WidgetHistoryController::class, 'index'])->middleware(['throttle:widget-history', 'widget.store']);
    Route::post('/history/{conversation}', [WidgetHistoryController::class, 'show'])->whereNumber('conversation')->middleware(['throttle:widget-history', 'widget.store']);
    // Sprint Bölüm 3: olay paketi (text/plain JSON da kabul — sendBeacon).
    Route::post('/events', [WidgetEventController::class, 'store'])->middleware([DecodeBeaconBody::class, 'throttle:widget-events', 'widget.store']);
    // Sprint Bölüm 4: profile göre 3 ürün — widget'ın karşılama mesajı da bunu kullanır (tek yol; eski /welcome ucu kaldırıldı).
    Route::post('/recommendations', WidgetRecommendationController::class)->middleware(['throttle:widget-recommendations', 'widget.store']);
});
