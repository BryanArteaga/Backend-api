<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/estado', function() {
    return response()->json([
        'sucess' => true,
        'message' => 'API funcionando corretamente',
        'version' => '1.0'
    ],200);
});