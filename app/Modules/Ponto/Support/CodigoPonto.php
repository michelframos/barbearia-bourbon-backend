<?php

namespace App\Modules\Ponto\Support;

use App\Modules\Assistentes\Models\AssistenteModel;
use App\Modules\Barbeiros\Models\BarbeiroModel;
use App\Modules\Core\Support\EmpresaContext;
final class CodigoPonto
{
    public static function normalizar(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $digitos = preg_replace('/\D+/', '', (string) $valor) ?? '';

        return $digitos === '' ? null : $digitos;
    }

    /**
     * @return list<mixed>
     */
    public static function regras(?int $excetoBarbeiroId = null, ?int $excetoAssistenteId = null): array
    {
        return [
            'nullable',
            'string',
            'regex:/^\d{4,6}$/',
            function (string $attribute, mixed $value, \Closure $fail) use ($excetoBarbeiroId, $excetoAssistenteId): void {
                $codigo = self::normalizar($value);

                if ($codigo === null) {
                    return;
                }

                $idEmpresa = EmpresaContext::id();

                $existeBarbeiro = BarbeiroModel::query()
                    ->where('id_empresa', $idEmpresa)
                    ->where('codigo_ponto', $codigo)
                    ->when(
                        $excetoBarbeiroId !== null,
                        fn ($query) => $query->where('id', '!=', $excetoBarbeiroId)
                    )
                    ->exists();

                $existeAssistente = AssistenteModel::query()
                    ->where('id_empresa', $idEmpresa)
                    ->where('codigo_ponto', $codigo)
                    ->when(
                        $excetoAssistenteId !== null,
                        fn ($query) => $query->where('id', '!=', $excetoAssistenteId)
                    )
                    ->exists();

                if ($existeBarbeiro || $existeAssistente) {
                    $fail('Este código do ponto já está em uso por outro barbeiro ou assistente.');
                }
            },
        ];
    }
}
