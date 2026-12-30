<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::livewire('/login', 'auth.login')->name('login');
});

Route::middleware('auth')->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'));
    Route::livewire('/dashboard', 'dashboard')->name('dashboard');
    Route::livewire('/work-orders', 'work-orders.index')->name('work-orders.index');
    Route::livewire('/work-orders/{workOrder}', 'work-orders.show')->name('work-orders.show');
    Route::livewire('/work-orders/{workOrder}/print', 'work-orders.print')->name('work-orders.print');
    Route::livewire('/budgets', 'budgets.index')->name('budgets.index');
    Route::livewire('/users', 'users.index')->name('users.index');
    Route::livewire('/support', 'support.index')->name('support.index');

    Route::post('/logout', function () {
        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');
});