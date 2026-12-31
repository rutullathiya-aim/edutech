<?php

use App\Support\SignedInMarker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Marketing Website Routes
|--------------------------------------------------------------------------
|
| Served only on the marketing domain (e.g. edutech.com). The application
| itself lives on the app domain (e.g. app.edutech.com), so common app
| paths typed on the marketing domain are redirected there.
|
*/

Route::domain(config('app.marketing_domain'))->group(function (): void {
    Route::get('/', fn (Request $request): View|RedirectResponse => SignedInMarker::isPresent($request)
        ? redirect()->away(route('app.home'))
        : view('marketing.home'))
        ->name('home');

    Route::view('terms', 'marketing.terms')->name('marketing.terms');

    Route::view('privacy', 'marketing.privacy')->name('marketing.privacy');

    Route::get('login', fn (): RedirectResponse => redirect()->away(route('login')))
        ->name('marketing.login');

    Route::get('register', fn (): RedirectResponse => redirect()->away(route('schools.register')))
        ->name('marketing.register');
});
