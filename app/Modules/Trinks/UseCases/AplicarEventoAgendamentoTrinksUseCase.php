<?php

namespace App\Modules\Trinks\UseCases;

use App\Modules\Agendamentos\Models\AgendamentoModel;
use App\Modules\Core\Models\Empresa;
use App\Modules\Trinks\Services\TrinksHttpClient;
use App\Modules\Trinks\Services\TrinksVinculoService;
use App\Modules\Trinks\Support\ResultadoEventoTrinks;
use App\Modules\Trinks\Support\TrinksStatusMap;
use App\Modules\Trinks\Support\TrinksSyncContext;
use App\Modules\Trinks\Support\TrinksSyncModos;
use App\Modules\Trinks\Support\TrinksTexto;

class AplicarEventoAgendamentoTrinksUseCase
{
    /**
     * @param  array<string, mixed>  $evento
     */
    public function execute(array $evento): ResultadoEventoTrinks
    {
        $tipo = (int) ($evento['TipoDeEvento'] ?? 0);

        if (! in_array($tipo, [11, 12, 13], true)) {
            return ResultadoEventoTrinks::ignorado("Tipo de evento {$tipo} não tratado.");
        }

        $estabelecimento = (string) ($evento['IdDoEstabelecimento'] ?? '');
        $empresas = Empresa::query()->where('trinks_estabelecimento_id', $estabelecimento)->get();
        $empresa = $empresas->firstWhere('trinks_ativo', true);

        if ($empresa === null) {
            $inativa = $empresas->first();

            return $inativa === null
                ? ResultadoEventoTrinks::ignorado("Nenhuma empresa configurada com o estabelecimento {$estabelecimento}.")
                : ResultadoEventoTrinks::ignorado('Integração Trinks desligada para a empresa.', (int) $inativa->id);
        }

        $idEmpresa = (int) $empresa->id;

        if (! $empresa->integracaoTrinksPronta()) {
            return ResultadoEventoTrinks::ignorado('Integração Trinks incompleta (falta chave ou estabelecimento).', $idEmpresa);
        }

        if (! $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_AGENDAMENTOS)) {
            return ResultadoEventoTrinks::ignorado('Recebimento de agendamentos desligado nos modos de sincronização.', $idEmpresa);
        }

        $trinksId = (int) ($evento['IdDoAgendamento'] ?? 0);

        if ($trinksId <= 0) {
            return ResultadoEventoTrinks::ignorado('Evento sem IdDoAgendamento.', $idEmpresa);
        }

        return TrinksSyncContext::withoutOutbound(function () use ($empresa, $evento, $tipo, $trinksId, $idEmpresa): ResultadoEventoTrinks {
            if ($tipo === 13) {
                return $this->excluir($idEmpresa, $trinksId);
            }

            return $this->salvar($empresa, $evento, $trinksId);
        });
    }

    private function excluir(int $idEmpresa, int $trinksId): ResultadoEventoTrinks
    {
        $agendamento = AgendamentoModel::withTrashed()
            ->where('id_empresa', $idEmpresa)
            ->where('trinks_agendamento_id', $trinksId)
            ->first();

        if ($agendamento === null) {
            return ResultadoEventoTrinks::ignorado("Agendamento {$trinksId} não existe localmente para excluir.", $idEmpresa);
        }

        $agendamento->status_agenda = AgendamentoModel::STATUS_CANCELADO;
        $agendamento->trinks_sync_erro = null;
        $agendamento->trinks_sincronizado_em = now();
        $agendamento->save();

        if (! $agendamento->trashed()) {
            $agendamento->delete();
        }

        return ResultadoEventoTrinks::processado("Agendamento {$trinksId} cancelado e excluído.", $idEmpresa);
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    private function salvar(Empresa $empresa, array $evento, int $trinksId): ResultadoEventoTrinks
    {
        if ((int) ($evento['IdDoClienteNoEstabelecimento'] ?? 0) <= 0
            || (int) ($evento['IdDoServicoNoEstabelecimento'] ?? 0) <= 0) {
            return ResultadoEventoTrinks::ignorado('Evento sem cliente ou serviço.', (int) $empresa->id);
        }

        $idEmpresa = (int) $empresa->id;
        $client = TrinksHttpClient::para($empresa);
        $vinculo = new TrinksVinculoService($client);
        [$data, $hora] = TrinksTexto::partirDataHora((string) ($evento['DataHoraInicioDoAgendamento'] ?? ''));
        $duracao = (int) ($evento['DuracaoDoAgendamento'] ?? 30);
        $preco = TrinksTexto::decimal($evento['PrecoDoServicoNoAgendamento'] ?? 0);
        $telefone = $this->telefone($evento);

        $cliente = $vinculo->clienteLocal(
            $idEmpresa,
            (int) ($evento['IdDoClienteNoEstabelecimento'] ?? 0),
            (string) ($evento['NomeDoCliente'] ?? 'Cliente'),
            $telefone,
            $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_CLIENTES),
        );
        $profissionalId = isset($evento['IdDoProfissionalNoEstabelecimento'])
            ? (int) $evento['IdDoProfissionalNoEstabelecimento']
            : null;
        $papel = $vinculo->resolverProfissionalAgendamento(
            $idEmpresa,
            $profissionalId,
            isset($evento['NomeDoProfissional']) ? (string) $evento['NomeDoProfissional'] : null,
            [],
            $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_BARBEIROS),
            $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_ASSISTENTES),
        );
        $barbeiro = $papel['barbeiro'];
        $assistente = $papel['assistente'];

        $assistenteId = isset($evento['IdDoAssistenteNoEstabelecimento'])
            ? (int) $evento['IdDoAssistenteNoEstabelecimento']
            : (isset($evento['IdDoAssistente']) ? (int) $evento['IdDoAssistente'] : 0);

        if ($assistenteId > 0) {
            $assistenteDoEvento = $vinculo->assistenteLocal(
                $idEmpresa,
                $assistenteId,
                isset($evento['NomeDoAssistente']) ? (string) $evento['NomeDoAssistente'] : null,
                $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_ASSISTENTES),
            );
            if ($assistenteDoEvento !== null) {
                $assistente = $assistenteDoEvento;
            }
        }

        $servico = $vinculo->servicoLocal(
            $idEmpresa,
            (int) ($evento['IdDoServicoNoEstabelecimento'] ?? 0),
            (string) ($evento['NomeDoServicoNoEstabelecimento'] ?? 'Serviço'),
            $duracao,
            $preco,
            true,
            $empresa->trinksPodeReceber(TrinksSyncModos::ITEM_SERVICOS),
        );

        $vinculo->garantirBarbeiroServico($idEmpresa, $barbeiro?->id, (int) $servico->id);

        $agendamento = AgendamentoModel::withTrashed()
            ->where('id_empresa', $idEmpresa)
            ->where('trinks_agendamento_id', $trinksId)
            ->first();

        $dados = [
            'data' => $data,
            'hora' => $hora,
            'id_cliente' => $cliente->id,
            'id_barbeiro' => $barbeiro?->id,
            'id_servico' => $servico->id,
            'observacoes' => ($evento['Observacao'] ?? '') !== '' ? $evento['Observacao'] : null,
            'status_agenda' => TrinksStatusMap::deNome(isset($evento['Status']) ? (string) $evento['Status'] : null),
            'trinks_agendamento_id' => $trinksId,
            'trinks_sync_erro' => null,
            'trinks_sincronizado_em' => now(),
        ];

        if ($assistente !== null) {
            $dados['id_assistente'] = $assistente->id;
        }

        if ($agendamento === null) {
            AgendamentoModel::query()->create($dados + [
                'id_empresa' => $idEmpresa,
                'id_assistente' => $assistente?->id,
                'status' => 'a',
            ]);

            return ResultadoEventoTrinks::processado("Agendamento {$trinksId} criado.", $idEmpresa);
        }

        if ($agendamento->trashed() && $dados['status_agenda'] !== AgendamentoModel::STATUS_CANCELADO) {
            $agendamento->restore();
        }

        $agendamento->update($dados);

        if ($dados['status_agenda'] === AgendamentoModel::STATUS_CANCELADO && ! $agendamento->trashed()) {
            $agendamento->delete();

            return ResultadoEventoTrinks::processado("Agendamento {$trinksId} atualizado como cancelado.", $idEmpresa);
        }

        return ResultadoEventoTrinks::processado("Agendamento {$trinksId} atualizado.", $idEmpresa);
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    private function telefone(array $evento): ?string
    {
        $telefones = $evento['TelefoneDoCliente'] ?? [];

        if (! is_array($telefones) || $telefones === []) {
            return null;
        }

        $primeiro = $telefones[0] ?? null;

        if (! is_array($primeiro)) {
            return null;
        }

        return TrinksTexto::telefoneExibicao(
            isset($primeiro['TelefoneCompleto']) ? (string) $primeiro['TelefoneCompleto'] : null,
            isset($primeiro['DDD']) ? (string) $primeiro['DDD'] : null,
            isset($primeiro['Numero']) ? (string) $primeiro['Numero'] : null,
        );
    }
}
