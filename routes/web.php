<?php

declare(strict_types=1);

use App\Http\Controllers\KnowledgeBaseController;
use Illuminate\Support\Facades\Route;

Route::get('/', [KnowledgeBaseController::class, 'index'])->name('kb.index');
Route::post('/search', [KnowledgeBaseController::class, 'search'])->name('kb.search');
