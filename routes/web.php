<?php

use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\GenerationController;
use Illuminate\Support\Facades\Route;

// The app is the Generate page; guests are sent on to the login page by its auth middleware.
// Named "home" because the auth layouts link to it.
Route::redirect('/', 'generate')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // Kept as a name because the auth flows redirect to it.
    Route::redirect('dashboard', 'generate')->name('dashboard');

    Route::get('generate', [GenerationController::class, 'create'])->name('generations.create');
    Route::get('generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::post('generations', [GenerationController::class, 'store'])->name('generations.store');

    Route::post('credits', [CreditController::class, 'store'])->name('credits.store');

    Route::get('admin/report', ReportController::class)->middleware('can:view-admin-report')->name('admin.report');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
