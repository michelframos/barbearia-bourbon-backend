<?php

namespace App\Modules\Trinks\UseCases;

use App\Modules\Agendamentos\Models\AgendamentoModel;
use App\Modules\Core\Models\Empresa;
use App\Modules\Trinks\Exceptions\TrinksApiException;
use App\Modules\Trinks\Services\TrinksHttpClient;
use App\Modules\Trinks\Services\TrinksVinculoService;
use App\Modules\Trinks\Support\TrinksSyncContext;
use App\Modules\Trinks\Support\TrinksSyncModos;
use Illuminate\Validation\ValidationException;

class EnviarAgendamentoParaTrinksUseCase
{
    public const ACAO_SALVAR = 'salvar';

    public const ACAO_CONFIRMAR = 'confirmar';

    public const ACAO_CANCELAR = 'cancelar';

    /** @var array<string, string>|null */
    private ?array $modosOverride = null;

    public function execute(AgendamentoModel $agendamento, string $acao = self::ACAO_SALVAR): void
    {
        if (TrinksSyncContext::isInbound()) {
            return;
        }

        $empresa = Empresa::query()->find($agendamento->id_empresa);

        if ($empresa === null || ! $empresa->trinks_ativo) {
            return;
        }

        if (! $empresa->integracaoTrinksPronta()) {
            throw ValidationException::withMessages([
                'trinks' => ['Informe a chave e o ID do estabelecimento da Trinks.'],
            ]);
        }

        if (! $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_AGENDAMENTOS)) {
            return;
        }

        $client = TrinksHttpClient::para($empresa);
        $this->enviarComCliente($empresa, $agendamento, $acao, $client, new TrinksVinculoService($client));
    }

    /**
     * @param  array<string, string>|null  $modosOverride
     */
    public function enviarComCliente(
        Empresa $empresa,
        AgendamentoModel $agendamento,
        string $acao,
        TrinksHttpClient $client,
        TrinksVinculoService $vinculo,
        ?array $modosOverride = null,
    ): void {
        $this->modosOverride = $modosOverride;

        if (! $empresa->trinks_ativo || TrinksSyncContext::isInbound()) {
            return;
        }

        if (! $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_AGENDAMENTOS, $modosOverride)) {
            return;
        }

        $model = $this->recarregar($agendamento);

        try {
            if ($acao === self::ACAO_CANCELAR || $model->status_agenda === AgendamentoModel::STATUS_CANCELADO) {
                $this->cancelar($model, $client);
            } elseif ($acao === self::ACAO_CONFIRMAR) {
                $this->confirmar($empresa, $model, $client, $vinculo);
            } else {
                $this->salvar($empresa, $model, $client, $vinculo);
            }

            $model->update([
                'trinks_sync_erro' => null,
                'trinks_sincronizado_em' => now(),
            ]);
        } catch (TrinksApiException $exception) {
            $model->update([
                'trinks_sync_erro' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

            throw ValidationException::withMessages([
                'trinks' => [$exception->getMessage()],
            ]);
        }
    }

    private function salvar(
        Empresa $empresa,
        AgendamentoModel $model,
        TrinksHttpClient $client,
        TrinksVinculoService $vinculo,
    ): void {
        if (filled($model->trinks_agendamento_id)) {
            $assistenteId = $this->assistenteId($empresa, $model, $vinculo, $this->profissionalId($empresa, $model, $vinculo));
            $client->editarAgendamento((int) $model->trinks_agendamento_id, $this->payload($empresa, $model, $vinculo, false));

            if ($assistenteId === null) {
                $client->removerAssistente((int) $model->trinks_agendamento_id);
            }

            if ($model->status_agenda === AgendamentoModel::STATUS_CONFIRMADO) {
                $client->confirmarAgendamento((int) $model->trinks_agendamento_id);
            }

            return;
        }

        $id = $client->criarAgendamento($this->payload($empresa, $model, $vinculo, true));
        $model->update(['trinks_agendamento_id' => $id]);
    }

    private function confirmar(
        Empresa $empresa,
        AgendamentoModel $model,
        TrinksHttpClient $client,
        TrinksVinculoService $vinculo,
    ): void {
        if (! filled($model->trinks_agendamento_id)) {
            $id = $client->criarAgendamento($this->payload($empresa, $model, $vinculo, true));
            $model->update(['trinks_agendamento_id' => $id]);

            return;
        }

        $client->confirmarAgendamento((int) $model->trinks_agendamento_id);
    }

    private function cancelar(AgendamentoModel $model, TrinksHttpClient $client): void
    {
        if (! filled($model->trinks_agendamento_id)) {
            return;
        }

        $client->cancelarAgendamento((int) $model->trinks_agendamento_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(
        Empresa $empresa,
        AgendamentoModel $model,
        TrinksVinculoService $vinculo,
        bool $incluirConfirmado,
    ): array {
        $cliente = $model->cliente;
        $servico = $model->servico;

        if ($cliente === null || $servico === null) {
            throw new TrinksApiException('Agendamento sem cliente ou serviço para enviar à Trinks.');
        }

        $profissionalId = $this->profissionalId($empresa, $model, $vinculo);
        $assistenteId = $this->assistenteId($empresa, $model, $vinculo, $profissionalId);
        $data = $model->data?->format('Y-m-d');
        $hora = substr((string) $model->hora, 0, 5);

        $corpo = [
            'servicoId' => $vinculo->servicoIdParaEnvio(
                $servico,
                $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_SERVICOS, $this->modosOverride),
            ),
            'clienteId' => $vinculo->clienteIdParaEnvio(
                $cliente,
                $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_CLIENTES, $this->modosOverride),
            ),
            'dataHoraInicio' => $data.'T'.$hora.':00',
            'duracaoEmMinutos' => max(1, min(9999, (int) $servico->duracao_minutos)),
            'valor' => max(0, (float) $servico->preco),
            'observacoes' => (string) ($model->observacoes ?? ''),
        ];

        if ($profissionalId !== null) {
            $corpo['profissionalId'] = $profissionalId;
        }

        if ($assistenteId !== null) {
            $corpo['assistenteId'] = $assistenteId;
        }

        if ($incluirConfirmado) {
            $corpo['confirmado'] = in_array($model->status_agenda, [
                AgendamentoModel::STATUS_CONFIRMADO,
                AgendamentoModel::STATUS_EM_ATENDIMENTO,
            ], true);
        }

        return $corpo;
    }

    private function profissionalId(
        Empresa $empresa,
        AgendamentoModel $model,
        TrinksVinculoService $vinculo,
    ): ?int {
        return $vinculo->profissionalIdParaEnvio(
            $model->barbeiro,
            $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_BARBEIROS, $this->modosOverride),
        );
    }

    private function assistenteId(
        Empresa $empresa,
        AgendamentoModel $model,
        TrinksVinculoService $vinculo,
        ?int $profissionalId,
    ): ?int {
        if (! $empresa->trinksPodeEnviar(TrinksSyncModos::ITEM_ASSISTENTES, $this->modosOverride)) {
            return null;
        }

        $assistenteId = $vinculo->assistenteIdParaEnvio($model->assistente, true);

        if ($assistenteId !== null && $assistenteId === $profissionalId) {
            return null;
        }

        return $assistenteId;
    }

    private function recarregar(AgendamentoModel $agendamento): AgendamentoModel
    {
        $idEmpresa = (int) $agendamento->id_empresa;

        return AgendamentoModel::withTrashed()
            ->where('id_empresa', $idEmpresa)
            ->where('id', $agendamento->id)
            ->with([
                'cliente' => fn ($query) => $query->where('id_empresa', $idEmpresa),
                'assistente' => fn ($query) => $query->where('id_empresa', $idEmpresa),
                'barbeiro' => fn ($query) => $query->where('id_empresa', $idEmpresa),
                'servico' => fn ($query) => $query->where('id_empresa', $idEmpresa),
            ])
            ->firstOrFail();
    }
}
