<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamLogoController;
use App\Http\Controllers\Webhooks\MailChannelsWebhookController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::prefix('{current_team}')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
    });

// Without the web middleware, which would set a session cookie on a response
// meant to be cached.
Route::get('logos/{name}.png', [TeamLogoController::class, 'show'])
    ->where('name', '[A-Za-z0-9]{40}')
    ->withoutMiddleware('web')
    ->name('logos.show');

Route::post('webhooks/mailchannels', MailChannelsWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.mailchannels');

Route::get('invitations/{invitation}', [TeamInvitationController::class, 'show'])->name('invitations.show');

Route::middleware(['auth'])->group(function () {
    Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
});

require __DIR__.'/settings.php';
