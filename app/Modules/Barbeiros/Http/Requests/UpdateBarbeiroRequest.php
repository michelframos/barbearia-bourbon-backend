<?php

namespace App\Modules\Barbeiros\Http\Requests;

use App\Modules\Core\Support\EmpresaContext;
use App\Modules\Ponto\Support\CodigoPonto;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBarbeiroRequest extends FormRequest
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
        $barbeiroId = (int) $this->route('id');

        return [
            'id_empresa' => ['prohibited'],
            'nome' => ['sometimes', 'string', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:20'],
            'codigo_ponto' => CodigoPonto::regras($barbeiroId > 0 ? $barbeiroId : null),
            'status_operacional' => [
                'sometimes',
                'string',
                Rule::in(['disponivel', 'em_atendimento', 'offline', 'aguardando']),
            ],
            'hora_entrada' => ['nullable', 'date_format:H:i'],
            'status' => ['sometimes', 'string', Rule::in(['a', 'i'])],
            'servico_ids' => ['sometimes', 'array'],
            'servico_ids.*' => [
                'integer',
                Rule::exists('servicos', 'id')->where(
                    fn ($query) => $query->where('id_empresa', $idEmpresa)->whereNull('deleted_at')
                ),
            ],
        ];
    }
}
