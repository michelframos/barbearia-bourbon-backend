<?php

namespace App\Modules\Trinks\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Services\EmpresaConfigService;
use App\Modules\Trinks\Support\TrinksSyncModos;
use App\Modules\Trinks\UseCases\ExportarAgendamentosLocaisUseCase;
use App\Modules\Trinks\UseCases\ImportarAgendamentosTrinksUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TrinksAgendamentoController extends Controller
{
    public function __construct(
        private readonly EmpresaConfigService $empresaConfig,
        private readonly ImportarAgendamentosTrinksUseCase $importar,
        private readonly ExportarAgendamentosLocaisUseCase $exportar,
    ) {}

    public function importar(Request $request): JsonResponse
    {
        $modos = $this->modosDoRequest($request);

        return response()->json($this->importar->execute($this->empresaConfig->getEmpresa(), $modos));
    }

    public function exportar(Request $request): JsonResponse
    {
        $modos = $this->modosDoRequest($request);

        return response()->json($this->exportar->execute($this->empresaConfig->getEmpresa(), $modos));
    }

    /**
     * @return array<string, string>|null
     */
    private function modosDoRequest(Request $request): ?array
    {
        if (! $request->has('modos')) {
            return null;
        }

        $validado = $request->validate([
            'modos' => ['required', 'array'],
            'modos.agendamentos' => ['sometimes', 'string', Rule::in(TrinksSyncModos::MODOS)],
            'modos.clientes' => ['sometimes', 'string', Rule::in(TrinksSyncModos::MODOS)],
            'modos.barbeiros' => ['sometimes', 'string', Rule::in(TrinksSyncModos::MODOS)],
            'modos.assistentes' => ['sometimes', 'string', Rule::in(TrinksSyncModos::MODOS)],
            'modos.servicos' => ['sometimes', 'string', Rule::in(TrinksSyncModos::MODOS)],
        ]);

        return is_array($validado['modos'] ?? null) ? $validado['modos'] : null;
    }
}
