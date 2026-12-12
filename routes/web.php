<?php

use App\Http\Controllers\ExportController;
use App\Http\Controllers\HomeController;
use App\Livewire\Accounts;
use App\Livewire\Admin\Users;
use App\Livewire\Alerts;
use App\Livewire\Analyses;
use App\Livewire\Categories;
use App\Livewire\Health;
use App\Livewire\HouseholdPage;
use App\Livewire\ImportPage;
use App\Livewire\Imports;
use App\Livewire\Loans;
use App\Livewire\Recurrences;
use App\Livewire\Transactions;
use App\Livewire\Transfers;
use App\Livewire\Uncategorised;
use App\Livewire\Wealth;
use Illuminate\Support\Facades\Route;

// Sign-in, sign-out, password and two-factor routes are registered by Laravel Fortify (config/fortify.php).
// There is no registration route: users are created by an administrator.

Route::middleware('auth')->group(function () {
    Route::get('/', HomeController::class)->name('home');
    Route::get('/comptes', Accounts::class)->name('accounts');
    Route::get('/transactions', Transactions::class)->name('transactions');
    Route::get('/transactions/a-categoriser', Uncategorised::class)->name('uncategorised');
    Route::get('/virements', Transfers::class)->name('transfers');
    Route::get('/imports', Imports::class)->name('imports');
    Route::get('/imports/{id}', ImportPage::class)->name('imports.show');
    Route::get('/categories', Categories::class)->name('categories');
    Route::get('/analyses', Analyses::class)->name('analyses');
    Route::get('/charges', Recurrences::class)->name('recurrences');
    Route::get('/alertes', Alerts::class)->name('alerts');
    Route::get('/sante', Health::class)->name('health');
    Route::get('/credits', Loans::class)->name('loans');
    Route::get('/patrimoine', Wealth::class)->name('wealth');
    Route::get('/foyer', HouseholdPage::class)->name('household');
    // Exports are asked by POST: the choice of lines may be long, and no address of an export stays in a history.
    Route::view('/exports', 'exports')->name('exports');
    Route::post('/exports/transactions', [ExportController::class, 'transactions'])->name('exports.transactions');
    Route::post('/exports/donnees', [ExportController::class, 'data'])->name('exports.data');
    Route::view('/profil/securite', 'profile.security')->name('profile.security');

    Route::get('/administration/utilisateurs', Users::class)->middleware('can:admin')->name('admin.users');
});
