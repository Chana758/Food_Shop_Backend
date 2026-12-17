<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// The address of the API itself, also Render's health check
Route::get('/', fn () => response()->json([
    'name'   => config('app.name') . ' API',
    'status' => 'running',
    'ping'   => url('/api/ping'),
    'site'   => 'https://food-shop-api.vercel.app',
    'code'   => 'https://github.com/Chana758/Food_Shop_Backend',
], options: JSON_UNESCAPED_SLASHES));
