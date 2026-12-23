<?php

namespace App\Modules\Trinks\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Traits\AssertsEmpresaAccess;
use App\Modules\Trinks\Http\Resources\TrinksWebhookLogResource;
use App\Modules\Trinks\Models\TrinksWebhookLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class TrinksWebhookLogController extends Controller
{
    use AssertsEmpresaAccess;

    public function index(Request $request): AnonymousResourceCollection
    {
        $idEmpresa = $this->resolveIdEmpresa($request);

        $filtros = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', Rule::in(TrinksWebhookLog::STATUS)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        // Instalação single-company: chamadas sem empresa associada (estabelecimento errado,
        // assinatura inválida, corpo inválido) também pertencem a esta instalação.
        $logs = TrinksWebhookLog::query()
            ->where(fn (Builder $query) => $query->where('id_empresa', $idEmpresa)->orWhereNull('id_empresa'))
            ->when(
                ($filtros['status'] ?? null) !== null,
                fn (Builder $query) => $query->where('status', $filtros['status']),
            )
            ->orderByDesc('id')
            ->paginate((int) ($filtros['per_page'] ?? 20));

        return TrinksWebhookLogResource::collection($logs);
    }
}
