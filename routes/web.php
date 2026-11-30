<?php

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