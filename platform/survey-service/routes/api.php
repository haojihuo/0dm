<?php

use App\Http\Controllers\FileController;
use App\Http\Controllers\FillController;
use App\Http\Controllers\ResponseController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 * 管理接口：经网关 /api/v1/survey/** 透传到这里（自动带 /api 前缀），带租户上下文（X-Company-Id / X-User-Id / X-User-Name）。
 * 需登录填写：同样经网关鉴权后透传，路径 /api/v1/survey/fill/**。
 * 公开填写：网关 /api/v1/survey-public/** 不鉴权透传（只带 X-Forwarded-For / User-Agent）。
 */
Route::middleware(['gateway.context', 'actor'])->prefix('v1/survey')->group(function (): void {
    Route::get('/me', [SurveyController::class, 'me']);

    // 问卷
    Route::get('/surveys', [SurveyController::class, 'index']);
    Route::post('/surveys', [SurveyController::class, 'store']);
    Route::get('/surveys/{id}', [SurveyController::class, 'show'])->whereNumber('id');
    Route::put('/surveys/{id}', [SurveyController::class, 'update'])->whereNumber('id');
    Route::delete('/surveys/{id}', [SurveyController::class, 'destroy'])->whereNumber('id');
    Route::post('/surveys/{id}/copy', [SurveyController::class, 'copy'])->whereNumber('id');
    Route::post('/surveys/{id}/publish', [SurveyController::class, 'publish'])->whereNumber('id');
    Route::post('/surveys/{id}/pause', [SurveyController::class, 'pause'])->whereNumber('id');
    Route::post('/surveys/{id}/resume', [SurveyController::class, 'resume'])->whereNumber('id');
    Route::post('/surveys/{id}/end', [SurveyController::class, 'end'])->whereNumber('id');
    Route::post('/surveys/{id}/save-as-template', [TemplateController::class, 'saveFromSurvey'])->whereNumber('id');
    Route::get('/surveys/{id}/qrcode', [SurveyController::class, 'qrcode'])->whereNumber('id');

    // 统计 / 答卷
    Route::get('/surveys/{id}/stats', [StatsController::class, 'show'])->whereNumber('id');
    Route::get('/surveys/{id}/responses', [ResponseController::class, 'index'])->whereNumber('id');
    Route::get('/surveys/{id}/responses/export', [ResponseController::class, 'export'])->whereNumber('id');
    Route::get('/surveys/{id}/responses/{rid}', [ResponseController::class, 'show'])->whereNumber('id')->whereNumber('rid');
    Route::delete('/surveys/{id}/responses/{rid}', [ResponseController::class, 'destroy'])->whereNumber('id')->whereNumber('rid');
    Route::get('/files/{file_id}', [FileController::class, 'download']);

    // 模板
    Route::get('/templates', [TemplateController::class, 'index']);
    Route::get('/templates/{id}', [TemplateController::class, 'show'])->whereNumber('id');
    Route::post('/templates/{id}/use', [TemplateController::class, 'use'])->whereNumber('id');
    Route::delete('/templates/{id}', [TemplateController::class, 'destroy'])->whereNumber('id');

    // 需登录填写（企业成员）
    Route::get('/fill/{code}', [FillController::class, 'showAuthed']);
    Route::post('/fill/{code}/responses', [FillController::class, 'submitAuthed'])->middleware('throttle:survey-submit');
    Route::post('/fill/{code}/files', [FillController::class, 'uploadAuthed']);
});

Route::middleware(['throttle:survey-public'])->prefix('v1/survey-public')->group(function (): void {
    Route::get('/{code}', [FillController::class, 'showPublic']);
    Route::post('/{code}/responses', [FillController::class, 'submitPublic'])->middleware('throttle:survey-submit');
    Route::post('/{code}/files', [FillController::class, 'uploadPublic']);
});
