<?php

use App\Http\Controllers\ProbeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Sondas de la práctica 4.4: vida del proceso y disponibilidad de PostgreSQL.
Route::get('/health', [ProbeController::class, 'health']);
Route::get('/ready', [ProbeController::class, 'ready']);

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