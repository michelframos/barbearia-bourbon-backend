<?php

namespace App\Modules\Ponto\UseCases;

use App\Modules\Assistentes\DTOs\AssistenteDTO;
use App\Modules\Assistentes\Models\AssistenteModel;
use App\Modules\Assistentes\UseCases\UpdateAssistenteUseCase;
use App\Modules\Barbeiros\DTOs\BarbeiroDTO;
use App\Modules\Barbeiros\Models\BarbeiroModel;
use App\Modules\Barbeiros\UseCases\UpdateBarbeiroUseCase;
use App\Modules\Core\Support\EmpresaContext;
use App\Modules\Ponto\Support\CodigoPonto;
use Illuminate\Validation\ValidationException;

class BaterPontoPorCodigoUseCase
{
    public function __construct(
        private readonly UpdateBarbeiroUseCase $updateBarbeiro,
        private readonly UpdateAssistenteUseCase $updateAssistente,
    ) {}

    /**
     * @return array{tipo: string, id: int, nome: string, status_operacional: string, acao: string}
     */
    public function execute(string $codigoBruto): array
    {
        $codigo = CodigoPonto::normalizar($codigoBruto);

        if ($codigo === null || strlen($codigo) < 4 || strlen($codigo) > 6) {
            throw ValidationException::withMessages([
                'codigo' => ['Informe um código de 4 a 6 dígitos.'],
            ]);
        }

        $idEmpresa = EmpresaContext::id();

        $barbeiro = BarbeiroModel::query()
            ->where('id_empresa', $idEmpresa)
            ->where('codigo_ponto', $codigo)
            ->where('status', 'a')
            ->first();

        if ($barbeiro !== null) {
            return $this->baterBarbeiro($barbeiro);
        }

        $assistente = AssistenteModel::query()
            ->where('id_empresa', $idEmpresa)
            ->where('codigo_ponto', $codigo)
            ->where('status', 'a')
            ->first();

        if ($assistente !== null) {
            return $this->baterAssistente($assistente);
        }

        throw ValidationException::withMessages([
            'codigo' => ['Código inválido.'],
        ]);
    }

    /**
     * @return array{tipo: string, id: int, nome: string, status_operacional: string, acao: string}
     */
    private function baterBarbeiro(BarbeiroModel $barbeiro): array
    {
        $entrada = $barbeiro->status_operacional === 'offline';
        $payload = $entrada
            ? [
                'status_operacional' => 'disponivel',
                'hora_entrada' => now()->format('H:i'),
                'status' => 'a',
            ]
            : [
                'status_operacional' => 'offline',
                'hora_entrada' => null,
            ];

        $updated = $this->updateBarbeiro->execute($barbeiro, BarbeiroDTO::fromRequest($payload));

        return [
            'tipo' => 'barbeiro',
            'id' => (int) $updated->id,
            'nome' => (string) $updated->nome,
            'status_operacional' => (string) $updated->status_operacional,
            'acao' => $entrada ? 'entrada' : 'saida',
        ];
    }

    /**
     * @return array{tipo: string, id: int, nome: string, status_operacional: string, acao: string}
     */
    private function baterAssistente(AssistenteModel $assistente): array
    {
        $entrada = $assistente->status_operacional === 'offline';
        $payload = $entrada
            ? [
                'status_operacional' => 'livre',
            ]
            : [
                'status_operacional' => 'offline',
            ];

        $updated = $this->updateAssistente->execute($assistente, AssistenteDTO::fromRequest($payload));

        return [
            'tipo' => 'assistente',
            'id' => (int) $updated->id,
            'nome' => (string) $updated->nome,
            'status_operacional' => (string) $updated->status_operacional,
            'acao' => $entrada ? 'entrada' : 'saida',
        ];
    }
}
