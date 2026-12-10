<?php

use App\Modules\Ponto\Http\Controllers\PontoController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:10,1', 'empresa'])
    ->post('/ponto/bater', [PontoController::class, 'bater']);
