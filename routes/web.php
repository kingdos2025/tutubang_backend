<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'name' => '药草88号 API',
        'status' => 'ok',
        'api_prefix' => '/api/v1',
    ], 200, [], JSON_UNESCAPED_UNICODE);
});

Route::post('/broadcasting/auth', [\Illuminate\Broadcasting\BroadcastController::class, 'authenticate'])
    ->middleware('auth:sanctum');
