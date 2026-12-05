<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Route::get('/', function () {
//     return view('welcome');
// });
Route::get('/', function () {
    return response()->json([
        'success' => true,
        'message' => 'RoundneckNG API is running.',
    ]);
});

Route::get('/reset-password/{token}', function (string $token, Request $request) {
    return redirect(rtrim(config('shop.frontend_url'), '/').'/reset-password/'.$token.'?email='.urlencode((string) $request->query('email', '')));
})->name('password.reset');
