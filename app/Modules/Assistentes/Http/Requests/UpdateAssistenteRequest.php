<?php

namespace App\Modules\Assistentes\Http\Requests;

use App\Modules\Core\Support\EmpresaContext;
use App\Modules\Ponto\Support\CodigoPonto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssistenteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('codigo_ponto')) {
            $this->merge([
                'codigo_ponto' => CodigoPonto::normalizar($this->input('codigo_ponto')),
            ]);
        }
    }

    public function rules(): array
    {
        $idEmpresa = EmpresaContext::id();
        $assistenteId = (int) $this->route('id');

        return [
            'id_empresa' => ['prohibited'],
            'nome' => ['sometimes', 'string', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:20'],
            'codigo_ponto' => CodigoPonto::regras(null, $assistenteId > 0 ? $assistenteId : null),
            'turno' => ['nullable', 'string', 'max:20'],
            'ordem_sequencial' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:9999'],
            'hora_checkin' => ['sometimes', 'nullable', 'date'],
            'status_operacional' => ['sometimes', 'string', Rule::in(['livre', 'exclusiva', 'offline'])],
            'status' => ['sometimes', 'string', Rule::in(['a', 'i'])],
            'vinculos_barbeiro_dia' => ['sometimes', 'array'],
            'vinculos_barbeiro_dia.*.id_barbeiro' => [
                'required_with:vinculos_barbeiro_dia',
                'integer',
                Rule::exists('barbeiros', 'id')->where(
                    fn ($query) => $query->where('id_empresa', $idEmpresa)
                ),
            ],
            'vinculos_barbeiro_dia.*.dia_semana' => [
                'required_with:vinculos_barbeiro_dia',
                'integer',
                'min:0',
                'max:6',
            ],
        ];
    }
}
