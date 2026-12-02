<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

/*
 * 业务接口：经网关 /api/v1/weboffice/** 透传到这里（自动带 /api 前缀），带租户上下文。
 * WPS 回调与签名直链在 routes/callback.php（无 /api 前缀、无 session）。
 */
Route::middleware(['gateway.context'])->prefix('v1/weboffice')->group(function (): void {
    Route::get('/config', [DocumentController::class, 'config']);
    Route::get('/documents', [DocumentController::class, 'index']);
    Route::post('/documents', [DocumentController::class, 'store']);
    Route::get('/documents/{file_id}', [DocumentController::class, 'show']);
    Route::post('/documents/{file_id}/token', [DocumentController::class, 'token']);
    Route::get('/documents/{file_id}/download', [DocumentController::class, 'download']);
    Route::delete('/documents/{file_id}', [DocumentController::class, 'destroy']);
});
