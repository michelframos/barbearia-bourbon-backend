<?php

namespace App\Modules\Trinks\UseCases;

use App\Modules\Agendamentos\Models\AgendamentoModel;
use App\Modules\Core\Models\Empresa;
use App\Modules\Trinks\Services\TrinksHttpClient;
use App\Modules\Trinks\Services\TrinksVinculoService;
use App\Modules\Trinks\Support\EventoAgendamentoTrinks;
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
        $tipo = EventoAgendamentoTrinks::fromPayload($evento);

        if ($tipo === null) {
            $tipoRecebido = $this->descrever($evento['TipoDeEvento'] ?? null);
            $acaoRecebida = $this->descrever($evento['Action'] ?? null);

            return ResultadoEventoTrinks::ignorado("Combinação não tratada: TipoDeEvento {$tipoRecebido}, Action {$acaoRecebida}.");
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

        return TrinksSyncContext::withoutOutbound(fn (): ResultadoEventoTrinks => match ($tipo) {
            EventoAgendamentoTrinks::Inclusao => $this->incluir($empresa, $evento, $trinksId),
            EventoAgendamentoTrinks::Alteracao => $this->alterar($empresa, $evento, $trinksId),
            EventoAgendamentoTrinks::Exclusao => $this->excluir($idEmpresa, $trinksId),
        });
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    private function incluir(Empresa $empresa, array $evento, int $trinksId): ResultadoEventoTrinks
    {
        $idEmpresa = (int) $empresa->id;

        if ($this->buscar($idEmpresa, $trinksId) !== null) {
            return ResultadoEventoTrinks::ignorado("Agendamento {$trinksId} já existe localmente para inclusão.", $idEmpresa);
        }

        $dados = $this->dados($empresa, $evento, $trinksId);

        if ($dados === null) {
            return ResultadoEventoTrinks::ignorado('Evento sem cliente ou serviço.', $idEmpresa);
        }

        $this->criar($idEmpresa, $dados);

        return ResultadoEventoTrinks::processado("Agendamento {$trinksId} criado.", $idEmpresa);
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    private function alterar(Empresa $empresa, array $evento, int $trinksId): ResultadoEventoTrinks
    {
        $idEmpresa = (int) $empresa->id;
        $dados = $this->dados($empresa, $evento, $trinksId);

        if ($dados === null) {
            return ResultadoEventoTrinks::ignorado('Evento sem cliente ou serviço.', $idEmpresa);
        }

        $agendamento = $this->buscar($idEmpresa, $trinksId);

        if ($agendamento === null) {
            $this->criar($idEmpresa, $dados);

            return ResultadoEventoTrinks::processado("Agendamento {$trinksId} criado a partir de alteração (não existia localmente).", $idEmpresa);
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

    private function excluir(int $idEmpresa, int $trinksId): ResultadoEventoTrinks
    {
        $agendamento = $this->buscar($idEmpresa, $trinksId);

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

    private function buscar(int $idEmpresa, int $trinksId): ?AgendamentoModel
    {
        return AgendamentoModel::withTrashed()
            ->where('id_empresa', $idEmpresa)
            ->where('trinks_agendamento_id', $trinksId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function criar(int $idEmpresa, array $dados): void
    {
        AgendamentoModel::query()->create($dados + [
            'id_empresa' => $idEmpresa,
            'id_assistente' => null,
            'status' => 'a',
        ]);
    }

    private function descrever(mixed $valor): string
    {
        if ($valor === null) {
            return 'ausente';
        }

        return is_scalar($valor) ? mb_substr((string) $valor, 0, 20) : 'inválido';
    }

    /**
     * @param  array<string, mixed>  $evento
     * @return array<string, mixed>|null
     */
    private function dados(Empresa $empresa, array $evento, int $trinksId): ?array
    {
        if ((int) ($evento['IdDoClienteNoEstabelecimento'] ?? 0) <= 0
            || (int) ($evento['IdDoServicoNoEstabelecimento'] ?? 0) <= 0) {
            return null;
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

        return $dados;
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
