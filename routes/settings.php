<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamEmailSendingController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamLogoController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Controllers\Teams\TeamModuleController;
use App\Http\Controllers\Teams\TeamStorageController;
use App\Http\Controllers\Teams\TeamThemeColorController;
use App\Http\Middleware\EnsureTeamMembership;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    Route::get('settings/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('settings/teams', [TeamController::class, 'store'])->name('teams.store');

    Route::middleware(EnsureTeamMembership::class)->group(function () {
        Route::get('settings/teams/{team}', [TeamController::class, 'edit'])->name('teams.edit');
        Route::patch('settings/teams/{team}', [TeamController::class, 'update'])->name('teams.update');
        Route::delete('settings/teams/{team}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('settings/teams/{team}/switch', [TeamController::class, 'switch'])->name('teams.switch');
        Route::delete('settings/teams/{team}/leave', [TeamController::class, 'leave'])->name('teams.leave');

        Route::patch('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
        Route::delete('settings/teams/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');
        Route::patch('settings/teams/{team}/members/{user}/modules', [TeamMemberController::class, 'updateModule'])->name('teams.members.modules.update');

        Route::post('settings/teams/{team}/logo', [TeamLogoController::class, 'update'])->middleware('throttle:20,1')->name('teams.logo.update');
        Route::delete('settings/teams/{team}/logo', [TeamLogoController::class, 'destroy'])->name('teams.logo.destroy');
        Route::patch('settings/teams/{team}/theme-color', TeamThemeColorController::class)->name('teams.theme-color.update');

        Route::patch('settings/teams/{team}/modules', [TeamModuleController::class, 'update'])->name('teams.modules.update');
        Route::patch('settings/teams/{team}/email-sending', [TeamEmailSendingController::class, 'update'])->name('teams.email-sending.update');
        Route::post('settings/teams/{team}/email-sending/dkim', [TeamEmailSendingController::class, 'createDkim'])->middleware('throttle:6,1')->name('teams.email-sending.dkim');
        Route::post('settings/teams/{team}/email-sending/check', [TeamEmailSendingController::class, 'check'])->middleware('throttle:6,1')->name('teams.email-sending.check');
        Route::post('settings/teams/{team}/email-sending/delivery-events', [TeamEmailSendingController::class, 'connectDeliveryEvents'])->middleware('throttle:6,1')->name('teams.email-sending.delivery-events');
        Route::patch('settings/teams/{team}/storage', [TeamStorageController::class, 'update'])->name('teams.storage.update');
        Route::post('settings/teams/{team}/storage/check', [TeamStorageController::class, 'check'])->middleware('throttle:6,1')->name('teams.storage.check');

        Route::post('settings/teams/{team}/invitations', [TeamInvitationController::class, 'store'])->name('teams.invitations.store');
        Route::post('settings/teams/{team}/invitations/{invitation}/resend', [TeamInvitationController::class, 'resend'])->name('teams.invitations.resend');
        Route::delete('settings/teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
