<?php

use App\Http\Controllers\HomeController;
use App\Livewire\Admin\Users;
use Illuminate\Support\Facades\Route;

// Sign-in, sign-out, password and two-factor routes are registered by Laravel Fortify (config/fortify.php).
// There is no registration route: users are created by an administrator.

Route::middleware('auth')->group(function () {
    Route::get('/', HomeController::class)->name('home');
    Route::view('/profil/securite', 'profile.security')->name('profile.security');

    Route::get('/administration/utilisateurs', Users::class)->middleware('can:admin')->name('admin.users');
});
