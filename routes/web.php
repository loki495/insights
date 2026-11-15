<?php

use App\Http\Middleware\DisableRegistrationInDemoMode;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::middleware(['auth', 'verified'])->group(function () {
    Volt::route('/', 'admin.dashboard')->name('dashboard');
    Route::get('/home', fn () => redirect()->route('dashboard'))->name('home');

    Route::name('linked-accounts.')->group(function () {
        Volt::route('linked-accounts', 'admin.linked-accounts.index')->name('index');
        Volt::route('linked-accounts/{linkedAccount}/accounts', 'admin.accounts.index')->name('accounts.index');
        Volt::route('linked-accounts/{linkedAccount}/account/{account}/transactions', 'admin.accounts.show')->name('accounts.show');
    });

    Volt::route('original-categories', 'admin.original-categories.index')->name('original-categories.index');
    Volt::route('transactions/create/{account?}', 'admin.transactions.edit')->name('transactions.create');
    Volt::route('transactions/{transaction?}/edit', 'admin.transactions.edit')->name('transactions.edit');

    Route::name('categories.')->group(function () {
        Volt::route('/categories', 'admin.categories.index')->name('index');
        Volt::route('/categories/create', 'admin.categories.edit')->name('create');
        Volt::route('/categories/{category}', 'admin.categories.edit')->name('show');
        Volt::route('/categories/{category}/edit', 'admin.categories.edit')->name('edit');
    });

    Route::name('category-rules.')->group(function () {
        Volt::route('/category-rules', 'admin.category-rules.index')->name('index');
        Volt::route('/category-rules/create', 'admin.category-rules.edit')->name('create');
        Volt::route('/category-rules/{categoryRule}/edit', 'admin.category-rules.edit')->name('edit');
    });

    Route::name('reports.')->group(function () {
        Volt::route('reports/balance', 'admin.reports.balance.index')->name('balance.index');
        Volt::route('reports/income-expense', 'admin.reports.income-expense.index')->name('income-expense.index');
        Volt::route('reports/category/{category?}', 'admin.reports.category.index')->name('category.index');
        Volt::route('reports/category/', 'admin.reports.category.index')->name('category.index.all');
    });
});

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Volt::route('settings/profile', 'settings.profile')->name('settings.profile');
    Volt::route('settings/password', 'settings.password')->name('settings.password');
    Volt::route('settings/appearance', 'settings.appearance')->name('settings.appearance');

    Volt::route('settings/passkeys', 'settings.passkeys')
        ->middleware(['password.confirm', DisableRegistrationInDemoMode::class])
        ->name('settings.passkeys');
});

// Passkey endpoints discovery document (https://passkeys.dev/docs/reference/well-known-url/).
Route::get('.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => route('settings.passkeys'),
    'manage' => route('settings.passkeys'),
]))->middleware(DisableRegistrationInDemoMode::class)->name('well-known.passkeys');

require __DIR__.'/auth.php';
