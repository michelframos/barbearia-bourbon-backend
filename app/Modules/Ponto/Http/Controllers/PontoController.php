<?php

namespace App\Modules\Ponto\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ponto\Support\CodigoPonto;
use App\Modules\Ponto\UseCases\BaterPontoPorCodigoUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PontoController extends Controller
{
    public function __construct(private readonly BaterPontoPorCodigoUseCase $bater) {}

    public function bater(Request $request): JsonResponse
    {
        $validado = $request->validate([
            'codigo' => ['required', 'string', 'max:20'],
        ]);

        $codigo = CodigoPonto::normalizar($validado['codigo'] ?? null) ?? '';

        return response()->json($this->bater->execute($codigo));
    }
}
