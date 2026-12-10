<?php

namespace App\Modules\Trinks\UseCases;

use App\Modules\Agendamentos\Models\AgendamentoModel;
use App\Modules\Core\Models\Empresa;
use App\Modules\Trinks\Exceptions\TrinksApiException;
use App\Modules\Trinks\Services\TrinksHttpClient;
use App\Modules\Trinks\Services\TrinksVinculoService;
use App\Modules\Trinks\Support\TrinksStatusMap;
use App\Modules\Trinks\Support\TrinksSyncContext;
use App\Modules\Trinks\Support\TrinksSyncModos;
use App\Modules\Trinks\Support\TrinksTexto;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportarAgendamentosTrinksUseCase
{
    /**
     * @param  array<string, mixed>|null  $modosOverride
     * @return array{criados: int, vinculados: int, ignorados: int, erros: array<int, string>}
     */
    public function execute(Empresa $empresa, ?array $modosOverride = null): array
    {
        if (! $empresa->trinks_ativo || ! $empresa->integracaoTrinksPronta()) {
            throw ValidationException::withMessages([
                'trinks' => ['Ative a integração e informe a chave e o ID do estabelecimento da Trinks.'],
            ]);
        }

        $modos = $empresa->trinksSyncModosEfetivos($modosOverride);
        $resultado = [
            'criados' => 0,
            'vinculados' => 0,
            'ignorados' => 0,
            'erros' => [],
        ];

        if (! TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_AGENDAMENTOS)) {
            return $resultado;
        }

        $client = TrinksHttpClient::para($empresa);
        $vinculo = new TrinksVinculoService($client);
        $dataInicio = now()->startOfDay()->format('Y-m-d\TH:i:s');
        $page = 1;

        do {
            $lista = $client->listarAgendamentos($page, $dataInicio);
            foreach ($lista['data'] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $this->importarItem($empresa, $vinculo, $item, $modos, $resultado);
            }

            $totalPages = max(1, (int) ($lista['totalPages'] ?? 1));
            $page++;
        } while ($page <= $totalPages && $page <= 200);

        return $resultado;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $modos
     * @param  array{criados: int, vinculados: int, ignorados: int, erros: array<int, string>}  $resultado
     */
    private function importarItem(
        Empresa $empresa,
        TrinksVinculoService $vinculo,
        array $item,
        array $modos,
        array &$resultado,
    ): void {
        $trinksId = (int) ($item['id'] ?? 0);
        $statusId = (int) ($item['status']['id'] ?? 0);

        if ($trinksId <= 0 || ! in_array($statusId, TrinksStatusMap::ABERTOS, true)) {
            $resultado['ignorados']++;

            return;
        }

        $idEmpresa = (int) $empresa->id;
        $clientePayload = is_array($item['cliente'] ?? null) ? $item['cliente'] : [];
        $servicoPayload = is_array($item['servico'] ?? null) ? $item['servico'] : [];

        if ((int) ($clientePayload['id'] ?? 0) <= 0 || (int) ($servicoPayload['id'] ?? 0) <= 0) {
            $resultado['erros'][] = 'Agendamento '.$trinksId.': Agendamento sem cliente ou serviço.';

            return;
        }

        $jaExiste = AgendamentoModel::withTrashed()
            ->where('id_empresa', $idEmpresa)
            ->where('trinks_agendamento_id', $trinksId)
            ->exists();

        if ($jaExiste) {
            $resultado['ignorados']++;

            return;
        }

        try {
            TrinksSyncContext::withoutOutbound(function () use ($vinculo, $item, $trinksId, $statusId, $idEmpresa, $clientePayload, $servicoPayload, $modos, &$resultado): void {
                [$data, $hora] = TrinksTexto::partirDataHora((string) ($item['dataHoraInicio'] ?? ''));
                $profissional = is_array($item['profissional'] ?? null) ? $item['profissional'] : [];
                $assistentePayload = is_array($item['assistente'] ?? null) ? $item['assistente'] : [];
                $assistenteIdPayload = (int) ($item['assistenteId'] ?? ($assistentePayload['id'] ?? 0));

                $papel = $vinculo->resolverProfissionalAgendamento(
                    $idEmpresa,
                    isset($profissional['id']) ? (int) $profissional['id'] : null,
                    isset($profissional['nome']) ? (string) $profissional['nome'] : null,
                    $profissional,
                    TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_BARBEIROS),
                    TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_ASSISTENTES),
                );
                $barbeiro = $papel['barbeiro'];
                $assistente = $papel['assistente'];

                if ($assistenteIdPayload > 0) {
                    $assistenteDoAgendamento = $vinculo->assistenteLocal(
                        $idEmpresa,
                        $assistenteIdPayload,
                        isset($assistentePayload['nome']) ? (string) $assistentePayload['nome'] : null,
                        TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_ASSISTENTES),
                    );
                    if ($assistenteDoAgendamento !== null) {
                        $assistente = $assistenteDoAgendamento;
                    }
                }

                $clienteLocal = $vinculo->clienteLocal(
                    $idEmpresa,
                    (int) $clientePayload['id'],
                    (string) ($clientePayload['nome'] ?? 'Cliente'),
                    null,
                    TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_CLIENTES),
                );
                $servicoLocal = $vinculo->servicoLocal(
                    $idEmpresa,
                    (int) $servicoPayload['id'],
                    (string) ($servicoPayload['nome'] ?? 'Serviço'),
                    (int) ($item['duracaoEmMinutos'] ?? 30),
                    TrinksTexto::decimal($item['valor'] ?? 0),
                    false,
                    TrinksSyncModos::podeReceber($modos, TrinksSyncModos::ITEM_SERVICOS),
                );

                $slot = null;

                if ($barbeiro !== null) {
                    $slot = AgendamentoModel::withTrashed()
                        ->where('id_empresa', $idEmpresa)
                        ->whereDate('data', $data)
                        ->whereTime('hora', $hora)
                        ->where('id_barbeiro', $barbeiro->id)
                        ->first();
                }

                if ($slot !== null) {
                    if (filled($slot->trinks_agendamento_id) && (int) $slot->trinks_agendamento_id !== $trinksId) {
                        throw new TrinksApiException('O horário local já está vinculado a outro agendamento da Trinks.');
                    }

                    $slot->trinks_agendamento_id = $trinksId;
                    $slot->trinks_sync_erro = null;
                    $slot->trinks_sincronizado_em = now();

                    if ($assistente !== null) {
                        $slot->id_assistente = $assistente->id;
                    }

                    if ($slot->trashed()) {
                        $slot->status_agenda = TrinksStatusMap::deId($statusId) ?? AgendamentoModel::STATUS_AGENDADO;
                        $slot->restore();
                    }

                    $slot->save();
                    $resultado['vinculados']++;

                    return;
                }

                $vinculo->garantirBarbeiroServico($idEmpresa, $barbeiro?->id, (int) $servicoLocal->id);

                DB::transaction(function () use ($idEmpresa, $data, $hora, $clienteLocal, $barbeiro, $assistente, $servicoLocal, $item, $statusId, $trinksId): void {
                    AgendamentoModel::query()->create([
                        'id_empresa' => $idEmpresa,
                        'data' => $data,
                        'hora' => $hora,
                        'id_cliente' => $clienteLocal->id,
                        'id_assistente' => $assistente?->id,
                        'id_barbeiro' => $barbeiro?->id,
                        'id_servico' => $servicoLocal->id,
                        'observacoes' => $item['observacoesDoEstabelecimento'] ?? null,
                        'status_agenda' => TrinksStatusMap::deId($statusId) ?? AgendamentoModel::STATUS_AGENDADO,
                        'status' => 'a',
                        'trinks_agendamento_id' => $trinksId,
                        'trinks_sync_erro' => null,
                        'trinks_sincronizado_em' => now(),
                    ]);
                });

                $resultado['criados']++;
            });
        } catch (\Throwable $exception) {
            $resultado['erros'][] = 'Agendamento '.$trinksId.': '.$exception->getMessage();
        }
    }
}
