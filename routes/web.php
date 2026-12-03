<?php

use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\FinancialAccountInvitationController;
use App\Http\Controllers\FinancialAccountSelectionController;
use App\Http\Controllers\SocialiteController;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Route::get('/', function () {
//     return view('welcome');
// });

// Route::get('/email/verify/{id}/{hash}', function (Request $request, string $id, string $hash) {
//     $user = User::findOrFail($id);

//     if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
//         abort(403);
//     }

//     if (! $user->hasVerifiedEmail()) {
//         $user->markEmailAsVerified();

//         event(new Verified($user));
//     }

//     return redirect('/');
// })->middleware(['signed'])->name('verification.verify');

// Route::post('/email/verification-notification', function (Request $request) {
//     $request->user()->sendEmailVerificationNotification();

//     return back();
// })->middleware(['auth', 'throttle:6,1'])->name('verification.send');

Route::get('/changelog', ChangelogController::class)
    ->name('changelog');

Route::get('/auth/{provider}/redirect', [SocialiteController::class, 'redirect'])
    ->name('socialite.redirect');

Route::get('/auth/{provider}/callback', [SocialiteController::class, 'callback'])
    ->name('socialite.callback');

Route::get('/manifest.webmanifest', function () {
    return response(file_get_contents(public_path('manifest.webmanifest')), 200, [
        'Content-Type' => 'application/manifest+json',
        'Cache-Control' => 'no-cache',
    ]);
})->name('pwa.manifest');

Route::get('/service-worker.js', function () {
    return response(file_get_contents(public_path('service-worker.js')), 200, [
        'Content-Type' => 'application/javascript; charset=UTF-8',
        'Cache-Control' => 'no-cache',
        'Service-Worker-Allowed' => '/',
    ]);
})->name('pwa.service-worker');

Route::get('/offline.html', function () {
    return response(file_get_contents(public_path('offline.html')), 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-cache',
    ]);
})->name('pwa.offline');

Route::prefix('convites/conta')->name('financial-account-invitations.')->group(function () {
    Route::get('/{token}', [FinancialAccountInvitationController::class, 'show'])
        ->where('token', '[a-f0-9]{64}')->name('show');
    Route::post('/{token}', [FinancialAccountInvitationController::class, 'accept'])
        ->where('token', '[a-f0-9]{64}')->middleware('throttle:12,1')->name('accept');
});

Route::post('/financial-account/selection', FinancialAccountSelectionController::class)
    ->middleware(['auth', 'verified:filament.admin.auth.email-verification.prompt'])
    ->name('financial-account.select');
