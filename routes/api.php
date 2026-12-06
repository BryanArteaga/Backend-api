<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Verificación de salud usada por la práctica 4.1 (sin autenticación).
Route::get('/health', function () {
    return response()->json(['status' => 'ok'], 200);
});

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