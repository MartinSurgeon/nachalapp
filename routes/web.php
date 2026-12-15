<?php

use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(base_path('routes/api.php'));

// Every other address loads the app; Vue Router shows the right screen.
Route::get('/{any?}', function () {
    $manifest = public_path('build/manifest.json');
    $shell = resource_path('views/app.blade.php');

    // Changes whenever the app is rebuilt, which makes phones install the new version.
    $version = file_exists($manifest)
        ? substr(md5(md5_file($manifest).filemtime($shell)), 0, 12)
        : null;

    return view('app', [
        'swVersion' => $version,
        'devServer' => file_exists(public_path('hot')),
    ]);
})->where('any', '.*');
