<?php

use App\Modules\ZoomRecordings\Http\Controllers\PublishRecordingController;
use App\Modules\ZoomRecordings\Http\Controllers\RecordingUploadController;
use App\Modules\ZoomRecordings\Http\Controllers\ZoomRecordingController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ZoomRecordingController::class, 'index'])->name('index');
Route::patch('recordings/{recording}', [ZoomRecordingController::class, 'update'])->name('update');
Route::delete('recordings/{recording}', [ZoomRecordingController::class, 'destroy'])->name('destroy');
Route::post('recordings/{recording}/retry', [ZoomRecordingController::class, 'retry'])->name('retry');
Route::get('recordings/{recording}/publish', [PublishRecordingController::class, 'show'])->name('review');
Route::post('recordings/{recording}/publish', [PublishRecordingController::class, 'store'])->name('publish');
Route::post('uploads', [RecordingUploadController::class, 'store'])->middleware('throttle:10,1')->name('uploads.store');
Route::post('uploads/{recording}/parts', [RecordingUploadController::class, 'parts'])->name('uploads.parts');
Route::post('uploads/{recording}/complete', [RecordingUploadController::class, 'complete'])->name('uploads.complete');
Route::delete('uploads/{recording}', [RecordingUploadController::class, 'destroy'])->name('uploads.destroy');
Route::get('settings', [ZoomRecordingController::class, 'settings'])->name('settings');
Route::put('settings', [ZoomRecordingController::class, 'updateSettings'])->name('settings.update');
