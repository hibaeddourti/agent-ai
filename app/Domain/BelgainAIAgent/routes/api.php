<?php

use App\Domain\BelgainAIAgent\Http\Controllers\JurisprudenceChatController;
use App\Domain\BelgainAIAgent\Http\Controllers\JurisprudenceImportRequestController;
use App\Domain\BelgainAIAgent\Http\Controllers\LegalChatController;
use App\Domain\BelgainAIAgent\Http\Controllers\LegalImportRequestController;
use App\Domain\BelgainAIAgent\Http\Controllers\LegalSearchController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/belgian-ai-agent')
    ->middleware(['api', 'auth:api', 'user.active', 'company.active', 'tenant'])
    ->group(function (): void {
        Route::post('/chat', LegalChatController::class);
        Route::post('/search', LegalSearchController::class);
        Route::post('/juportal/chat', JurisprudenceChatController::class);
        Route::get('/justel/import-requests/{legalImportRequest}', LegalImportRequestController::class);
        Route::get('/juportal/import-requests/{jurisprudenceImportRequest}', JurisprudenceImportRequestController::class);
    });
