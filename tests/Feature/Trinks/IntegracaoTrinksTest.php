<?php

namespace Tests\Feature\Trinks;

use App\Models\User;
use App\Modules\Agendamentos\Models\AgendamentoModel;
use App\Modules\Assistentes\Models\AssistenteModel;
use App\Modules\Barbeiros\Models\BarbeiroModel;
use App\Modules\Clientes\Models\ClienteModel;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Support\EmpresaContext;
use App\Modules\Servicos\Models\ServicoModel;
use App\Modules\Trinks\Contracts\VerifiesTrinksSnsSignature;
use App\Modules\Trinks\Exceptions\TrinksApiException;
use App\Modules\Trinks\Models\TrinksWebhookLog;
use App\Modules\Trinks\Support\ResultadoEventoTrinks;
use App\Modules\Trinks\Support\TrinksSyncModos;
use App\Modules\Trinks\UseCases\AplicarEventoAgendamentoTrinksUseCase;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class IntegracaoTrinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::query()->where('email', 'admin@email.com')->firstOrFail());
    }

    public function test_ativar_trinks_exige_chave_e_estabelecimento_e_nao_devolve_a_chave(): void
    {
        $this->putJson('/api/empresa', [
            'trinks_ativo' => true,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['trinks_api_key', 'trinks_estabelecimento_id']);

        $response = $this->putJson('/api/empresa', [
            'trinks_ativo' => true,
            'trinks_estabelecimento_id' => '1253',
            'trinks_api_key' => 'segredo-teste',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.trinks_ativo', true)
            ->assertJsonPath('data.trinks_estabelecimento_id', '1253')
            ->assertJsonPath('data.trinks_api_key_definida', true)
            ->assertJsonPath('data.trinks_sync_modos.agendamentos', 'ambos')
            ->assertJsonPath('data.trinks_sync_modos.assistentes', 'enviar');

        $this->assertArrayNotHasKey('trinks_api_key', $response->json('data'));
        $this->assertSame('segredo-teste', Empresa::query()->find(EmpresaContext::id())->trinks_api_key);

        $this->putJson('/api/empresa', [
            'trinks_ativo' => true,
            'trinks_estabelecimento_id' => '1253',
            'trinks_api_key' => '',
        ])->assertOk();

        $this->assertSame('segredo-teste', Empresa::query()->find(EmpresaContext::id())->trinks_api_key);
    }

    public function test_criar_agendamento_sem_integracao_nao_chama_a_trinks(): void
    {
        Http::fake();

        $this->postJson('/api/agendamentos', $this->payloadAgendamento())->assertCreated();

        Http::assertNothingSent();
        $this->assertNull(
            AgendamentoModel::query()->whereDate('data', now()->addDay()->toDateString())->value('trinks_agendamento_id')
        );
    }

    public function test_criar_agendamento_com_integracao_envia_e_grava_o_id(): void
    {
        $this->ativarTrinks();
        $this->fakeApi();

        $this->postJson('/api/agendamentos', $this->payloadAgendamento())->assertCreated();

        $agendamento = AgendamentoModel::query()
            ->whereDate('data', now()->addDay()->toDateString())
            ->whereTime('hora', '16:00')
            ->firstOrFail();

        $this->assertSame(71428, (int) $agendamento->trinks_agendamento_id);
        $this->assertNull($agendamento->trinks_sync_erro);

        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST' || ! str_contains($request->url(), '/v1/agendamentos')) {
                return false;
            }

            $corpo = $request->data();

            return ($corpo['confirmado'] ?? null) === false
                && ($corpo['clienteId'] ?? null) === 9001
                && ($corpo['servicoId'] ?? null) === 301
                && ($corpo['profissionalId'] ?? null) === 501;
        });
    }

    public function test_falha_da_trinks_mantem_o_agendamento_local_e_devolve_erro(): void
    {
        $this->ativarTrinks();
        $this->fakeApi(agendamentoStatus: 400);

        $this->postJson('/api/agendamentos', $this->payloadAgendamento())
            ->assertStatus(422)
            ->assertJsonPath('errors.trinks.0', 'Profissional inativo.');

        $agendamento = AgendamentoModel::query()
            ->whereDate('data', now()->addDay()->toDateString())
            ->firstOrFail();

        $this->assertNull($agendamento->trinks_agendamento_id);
        $this->assertSame('Profissional inativo.', $agendamento->trinks_sync_erro);
    }

    public function test_limite_429_da_trinks_devolve_mensagem_clara(): void
    {
        $this->ativarTrinks();
        Http::fake(fn () => Http::response('', 429));

        $this->postJson('/api/agendamentos', $this->payloadAgendamento())
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.trinks.0',
                'A Trinks limitou as requisições (429). Aguarde cerca de 1 minuto e tente de novo. O plano padrão permite 60 req/min e 5.000/mês.',
            );
    }

    public function test_cancelar_agendamento_vinculado_cancela_na_trinks(): void
    {
        $this->ativarTrinks();
        Http::fake(fn () => Http::response('', 204));

        $agendamento = AgendamentoModel::query()->where('status_agenda', AgendamentoModel::STATUS_AGENDADO)->firstOrFail();
        $agendamento->update(['trinks_agendamento_id' => 71428]);

        $this->postJson('/api/agendamentos/'.$agendamento->id.'/cancelar')->assertOk();

        Http::assertSent(function (Request $request) {
            return $request->method() === 'PATCH'
                && str_contains($request->url(), '/v1/agendamentos/71428/status/cancelado')
                && ($request->data()['quemCancelou'] ?? null) === 3;
        });

        $this->assertSoftDeleted('agendamentos', [
            'id' => $agendamento->id,
            'id_empresa' => EmpresaContext::id(),
        ]);
    }

    public function test_importar_cria_novos_vincula_slot_existente_e_ignora_repetido(): void
    {
        $this->ativarTrinks();
        $hoje = now()->toDateString();

        Http::fake(function (Request $request) use ($hoje) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/v1/agendamentos')) {
                return Http::response([
                    'page' => 1,
                    'pageSize' => 50,
                    'totalPages' => 1,
                    'totalRecords' => 3,
                    'data' => [
                        $this->itemTrinks(111, 4, 'Rafael Costa', 'Marcos Oliveira', 'Corte', $hoje.'T09:00:00'),
                        $this->itemTrinks(222, 3, 'Barbeiro Importado', 'Cliente Importado', 'Servico Importado', $hoje.'T18:00:00', 21, 2, 11),
                        $this->itemTrinks(333, 8, 'Rafael Costa', 'Marcos Oliveira', 'Corte', $hoje.'T15:00:00', 20, 1, 10, 333),
                    ],
                ]);
            }

            return Http::response([
                'page' => 1,
                'pageSize' => 50,
                'totalPages' => 1,
                'totalRecords' => 0,
                'data' => [],
            ]);
        });

        $primeira = $this->postJson('/api/agendamentos/trinks/importar')->assertOk();
        $primeira->assertJsonPath('criados', 1)
            ->assertJsonPath('vinculados', 1)
            ->assertJsonPath('ignorados', 1);

        $this->assertDatabaseHas('agendamentos', [
            'id_empresa' => EmpresaContext::id(),
            'trinks_agendamento_id' => 111,
        ]);
        $this->assertDatabaseHas('agendamentos', [
            'id_empresa' => EmpresaContext::id(),
            'trinks_agendamento_id' => 222,
        ]);
        $this->assertDatabaseMissing('agendamentos', [
            'trinks_agendamento_id' => 333,
        ]);

        $segunda = $this->postJson('/api/agendamentos/trinks/importar')->assertOk();
        $segunda->assertJsonPath('criados', 0)
            ->assertJsonPath('vinculados', 0);

        $this->assertSame(
            1,
            AgendamentoModel::withTrashed()->where('trinks_agendamento_id', 222)->count()
        );
    }

    public function test_exportar_envia_agendamentos_locais_sem_id_da_trinks(): void
    {
        $sequencia = 8000;
        foreach (AgendamentoModel::query()->whereNull('trinks_agendamento_id')->get() as $agendamento) {
            $sequencia++;
            $agendamento->update(['trinks_agendamento_id' => $sequencia]);
        }

        $this->postJson('/api/agendamentos', $this->payloadAgendamento())->assertCreated();
        $this->ativarTrinks();
        $this->fakeApi(agendamentoId: 88001);

        $this->postJson('/api/agendamentos/trinks/exportar')
            ->assertOk()
            ->assertJsonPath('enviados', 1)
            ->assertJsonPath('erros', []);

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 88001,
        ]);
    }

    public function test_webhook_confirma_assinatura_e_inclui_agendamento(): void
    {
        $this->ativarTrinks();
        $this->ignorarAssinaturaSns();
        Http::fake(fn () => Http::response([
            'page' => 1,
            'pageSize' => 50,
            'totalPages' => 1,
            'data' => [],
        ], 200));

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'sub-1',
            'SubscriptionConfirmation',
            'Confirme a inscrição',
            'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc',
        ))->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'ConfirmSubscription'));

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-inclusao',
            'Notification',
            json_encode($this->eventoAgendamento(11, 71428), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 71428,
            'status_agenda' => AgendamentoModel::STATUS_CONFIRMADO,
            'observacoes' => 'Teste',
        ]);
        $this->assertDatabaseHas('clientes', [
            'nome' => 'Ágata Cristina',
            'trinks_cliente_id' => 313603,
        ]);
        $this->assertDatabaseHas('servicos', [
            'nome' => 'Alisamento',
            'trinks_servico_id' => 5233,
        ]);
        $this->assertDatabaseHas('barbeiros', [
            'nome' => 'Profissional 14342',
            'trinks_profissional_id' => 14342,
        ]);

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-inclusao',
            'Notification',
            json_encode($this->eventoAgendamento(11, 71428), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertSame(1, AgendamentoModel::withTrashed()->where('trinks_agendamento_id', 71428)->count());
    }

    public function test_webhook_de_exclusao_cancela_e_ignora_integracao_desligada(): void
    {
        $this->ativarTrinks();
        $this->ignorarAssinaturaSns();
        Http::fake(fn () => Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200));

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-inclusao-2',
            'Notification',
            json_encode($this->eventoAgendamento(11, 71429), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-exclusao',
            'Notification',
            json_encode($this->eventoAgendamento(13, 71429, 'Cancelado'), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertSoftDeleted('agendamentos', [
            'trinks_agendamento_id' => 71429,
        ]);

        Empresa::query()->find(EmpresaContext::id())->update(['trinks_ativo' => false]);

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-off',
            'Notification',
            json_encode($this->eventoAgendamento(11, 80001), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertDatabaseMissing('agendamentos', [
            'trinks_agendamento_id' => 80001,
        ]);
    }

    public function test_webhook_de_inclusao_repetida_nao_altera_agendamento(): void
    {
        $this->prepararWebhook();

        $this->enviarEvento('msg-inc-1', $this->eventoAgendamento(11, 72001));

        $repetido = $this->eventoAgendamento(11, 72001);
        $repetido['Observacao'] = 'Outra observação';
        $repetido['PrecoDoServicoNoAgendamento'] = '50,00';
        $this->enviarEvento('msg-inc-2', $repetido);

        $this->assertSame(1, AgendamentoModel::withTrashed()->where('trinks_agendamento_id', 72001)->count());
        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 72001,
            'observacoes' => 'Teste',
        ]);
        $this->assertDatabaseHas('servicos', [
            'trinks_servico_id' => 5233,
            'preco' => 100,
        ]);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-inc-2',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Agendamento 72001 já existe localmente para inclusão.',
        ]);

        $this->enviarEvento('msg-exc-1', $this->eventoAgendamento(13, 72001, 'Cancelado'));
        $this->enviarEvento('msg-inc-3', $this->eventoAgendamento(11, 72001));

        $this->assertSoftDeleted('agendamentos', ['trinks_agendamento_id' => 72001]);
    }

    public function test_webhook_de_alteracao_atualiza_agendamento_existente(): void
    {
        $this->prepararWebhook();

        $this->enviarEvento('msg-inc-alt', $this->eventoAgendamento(11, 72002, 'Pendente'));

        $alteracao = $this->eventoAgendamento(12, 72002, 'Confirmado');
        $alteracao['DataHoraInicioDoAgendamento'] = '2026-12-02 10:30:00';
        $alteracao['Observacao'] = 'Remarcado';
        $this->enviarEvento('msg-alt', $alteracao);

        $agendamento = AgendamentoModel::query()->where('trinks_agendamento_id', 72002)->sole();

        $this->assertSame('2026-12-02', $agendamento->data->format('Y-m-d'));
        $this->assertSame('10:30', substr((string) $agendamento->hora, 0, 5));
        $this->assertSame('Remarcado', $agendamento->observacoes);
        $this->assertSame(AgendamentoModel::STATUS_CONFIRMADO, $agendamento->status_agenda);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-alt',
            'status' => TrinksWebhookLog::STATUS_PROCESSADO,
            'motivo' => 'Agendamento 72002 atualizado.',
        ]);
    }

    public function test_webhook_de_alteracao_cria_agendamento_inexistente(): void
    {
        $this->prepararWebhook();

        $this->enviarEvento('msg-alt-novo', $this->eventoAgendamento(12, 72003));

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 72003,
            'id_empresa' => EmpresaContext::id(),
        ]);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-alt-novo',
            'status' => TrinksWebhookLog::STATUS_PROCESSADO,
            'motivo' => 'Agendamento 72003 criado a partir de alteração (não existia localmente).',
        ]);
    }

    public function test_webhook_ignora_combinacao_invalida_de_tipo_e_action(): void
    {
        $this->prepararWebhook();

        $divergente = $this->eventoAgendamento(12, 72004);
        $divergente['Action'] = 1;
        $this->enviarEvento('msg-divergente', $divergente);

        $semAction = $this->eventoAgendamento(11, 72004);
        unset($semAction['Action']);
        $this->enviarEvento('msg-sem-action', $semAction);

        $this->assertDatabaseMissing('agendamentos', ['trinks_agendamento_id' => 72004]);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-divergente',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Combinação não tratada: TipoDeEvento 12, Action 1.',
        ]);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-sem-action',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Combinação não tratada: TipoDeEvento 11, Action ausente.',
        ]);
    }

    public function test_webhook_ignora_fechamento_de_conta(): void
    {
        $this->prepararWebhook();
        $antes = AgendamentoModel::withTrashed()->count();

        $evento = [
            'IdDoEstabelecimento' => 1253,
            'IdDoCliente' => 0,
            'IdDoClienteNoEstabelecimento' => 0,
            'IdPessoaDoProfissional' => 0,
            'IdDoProfissional' => 0,
            'IdDoProfissionalNoEstabelecimento' => 0,
            'IdDaTransacao' => 303557241,
            'IdsDosProfissionaisEnvolvidos' => [],
            'ValorDaCompra' => '10,80',
            'FormasPagamento' => [['FormaPagamento' => 'Descontar do Profissional', 'Valor' => 10.8]],
            'DataDoFechamento' => '2026-12-28 18:02:25',
            'IdDoProfissionalNoEstabelecimentoQueFechouConta' => 618594,
            'NomeDoProfissionalQueFechouConta' => 'Profissional Exemplo',
            'NomeDoCliente' => 'Cliente Exemplo',
            'TelefoneDoCliente' => [],
            'EnderecoDoCliente' => ['Logradouro' => '', 'Cidade' => '', 'UF' => ''],
            'Action' => 1,
            'TipoDeEvento' => 1,
            'TotalProdutos' => 10.8,
            'TotalRecebido' => 10.8,
            'FoiVendaParaProfissional' => true,
            'ClienteIdentificado' => true,
            'Itens' => [[
                'Id' => 5772606,
                'Nome' => 'Produto Exemplo',
                'Quantidade' => 10,
                'ValorUnitario' => 0.18,
                'Total' => 1.8,
                'TipoItem' => 2,
                'IdDoAgendamento' => 0,
            ]],
        ];

        $envelope = [
            'Type' => 'Notification',
            'MessageId' => 'd3e04c75-4d30-5db7-be03-2fd99d94b1b3',
            'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:webhook-estabelecimento-1253',
            'Message' => json_encode($evento, JSON_THROW_ON_ERROR),
            'Timestamp' => '2026-12-28T21:02:28.462Z',
            'SignatureVersion' => '1',
            'Signature' => base64_encode('assinatura'),
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService.pem',
            'UnsubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=Unsubscribe',
        ];

        $this->postJson('/api/webhooks/trinks', $envelope)->assertOk();

        $this->assertSame($antes, AgendamentoModel::withTrashed()->count());
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => $envelope['MessageId'],
            'tipo_evento' => 1,
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Combinação não tratada: TipoDeEvento 1, Action 1.',
        ]);
    }

    public function test_importar_com_clientes_nenhum_nao_cria_cliente_novo(): void
    {
        $this->ativarTrinks();
        $hoje = now()->toDateString();

        Http::fake(function (Request $request) use ($hoje) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/v1/agendamentos')) {
                return Http::response([
                    'page' => 1,
                    'pageSize' => 50,
                    'totalPages' => 1,
                    'totalRecords' => 1,
                    'data' => [
                        $this->itemTrinks(5010, 3, 'Barbeiro Modo', 'Cliente Modo Novo', 'Servico Modo', $hoje.'T17:00:00', 88, 77, 66),
                    ],
                ]);
            }

            return Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200);
        });

        $this->postJson('/api/agendamentos/trinks/importar', [
            'modos' => [
                'agendamentos' => TrinksSyncModos::MODO_RECEBER,
                'clientes' => TrinksSyncModos::MODO_NENHUM,
                'barbeiros' => TrinksSyncModos::MODO_AMBOS,
                'assistentes' => TrinksSyncModos::MODO_ENVIAR,
                'servicos' => TrinksSyncModos::MODO_AMBOS,
            ],
        ])->assertOk()
            ->assertJsonPath('criados', 0);

        $this->assertDatabaseMissing('clientes', [
            'nome' => 'Cliente Modo Novo',
        ]);
        $this->assertDatabaseMissing('agendamentos', [
            'trinks_agendamento_id' => 5010,
        ]);
    }

    public function test_exportar_com_agendamentos_nenhum_nao_envia(): void
    {
        $this->postJson('/api/agendamentos', $this->payloadAgendamento())->assertCreated();
        $this->ativarTrinks([
            'agendamentos' => TrinksSyncModos::MODO_NENHUM,
        ]);
        Http::fake();

        $this->postJson('/api/agendamentos/trinks/exportar')
            ->assertOk()
            ->assertJsonPath('enviados', 0)
            ->assertJsonPath('erros', []);

        Http::assertNothingSent();
    }

    public function test_webhook_ignora_quando_agendamentos_nao_recebe(): void
    {
        $this->ativarTrinks([
            'agendamentos' => TrinksSyncModos::MODO_ENVIAR,
        ]);
        $this->ignorarAssinaturaSns();
        Http::fake(fn () => Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200));

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-bloqueado',
            'Notification',
            json_encode($this->eventoAgendamento(11, 90011), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertDatabaseMissing('agendamentos', [
            'trinks_agendamento_id' => 90011,
        ]);
    }

    public function test_webhook_registra_processado_ignorado_e_duplicado(): void
    {
        $this->ativarTrinks();
        $this->ignorarAssinaturaSns();
        Http::fake(fn () => Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200));

        $envelope = $this->envelopeSns(
            'msg-log-1',
            'Notification',
            json_encode($this->eventoAgendamento(11, 60001), JSON_THROW_ON_ERROR),
        );

        $this->postJson('/api/webhooks/trinks', $envelope)->assertOk();
        $this->postJson('/api/webhooks/trinks', $envelope)->assertOk();

        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-log-1',
            'status' => TrinksWebhookLog::STATUS_PROCESSADO,
            'id_empresa' => EmpresaContext::id(),
            'id_estabelecimento_trinks' => '1253',
            'tipo_evento' => 11,
            'id_agendamento_trinks' => 60001,
            'http_status' => 200,
        ]);
        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-log-1',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Mensagem já processada (duplicada).',
        ]);

        Empresa::query()->find(EmpresaContext::id())->update(['trinks_ativo' => false]);

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-log-off',
            'Notification',
            json_encode($this->eventoAgendamento(11, 60002), JSON_THROW_ON_ERROR),
        ))->assertOk();

        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-log-off',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Integração Trinks desligada para a empresa.',
            'id_empresa' => EmpresaContext::id(),
        ]);

        $log = TrinksWebhookLog::query()->where('message_id', 'msg-log-off')->firstOrFail();
        $this->assertStringContainsString('msg-log-off', (string) $log->payload);
    }

    public function test_webhook_registra_erro_de_assinatura_e_corpo_invalido(): void
    {
        $this->ativarTrinks();
        $this->app->instance(VerifiesTrinksSnsSignature::class, new class implements VerifiesTrinksSnsSignature
        {
            public function assertValid(array $envelope): void
            {
                throw new TrinksApiException('Assinatura SNS inválida.');
            }
        });

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-assinatura',
            'Notification',
            json_encode($this->eventoAgendamento(11, 60003), JSON_THROW_ON_ERROR),
        ))->assertStatus(403);

        $this->assertDatabaseHas('trinks_webhook_logs', [
            'message_id' => 'msg-assinatura',
            'status' => TrinksWebhookLog::STATUS_ERRO,
            'motivo' => 'Assinatura SNS inválida.',
            'http_status' => 403,
            'id_estabelecimento_trinks' => '1253',
        ]);

        $this->call('POST', '/api/webhooks/trinks', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'nao e json')
            ->assertOk();

        $this->assertDatabaseHas('trinks_webhook_logs', [
            'payload' => 'nao e json',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'Corpo vazio ou não é JSON.',
        ]);
    }

    public function test_webhook_registra_excecao_do_processamento(): void
    {
        $this->ativarTrinks();
        $this->ignorarAssinaturaSns();
        $this->app->instance(AplicarEventoAgendamentoTrinksUseCase::class, new class extends AplicarEventoAgendamentoTrinksUseCase
        {
            public function execute(array $evento): ResultadoEventoTrinks
            {
                throw new RuntimeException('Falha simulada');
            }
        });

        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            'msg-excecao',
            'Notification',
            json_encode($this->eventoAgendamento(11, 60004), JSON_THROW_ON_ERROR),
        ))->assertStatus(500);

        $log = TrinksWebhookLog::query()->where('message_id', 'msg-excecao')->firstOrFail();
        $this->assertSame(TrinksWebhookLog::STATUS_ERRO, $log->status);
        $this->assertSame(500, $log->http_status);
        $this->assertStringContainsString('Falha simulada', (string) $log->erro);
    }

    public function test_listagem_de_logs_do_webhook_mostra_da_empresa_e_sem_empresa(): void
    {
        $this->ativarTrinks();

        TrinksWebhookLog::query()->create([
            'id_empresa' => EmpresaContext::id(),
            'status' => TrinksWebhookLog::STATUS_PROCESSADO,
            'motivo' => 'da empresa',
        ]);
        TrinksWebhookLog::query()->create([
            'id_estabelecimento_trinks' => '1253',
            'status' => TrinksWebhookLog::STATUS_ERRO,
            'motivo' => 'sem empresa, mesmo estabelecimento',
        ]);
        TrinksWebhookLog::query()->create([
            'id_empresa' => EmpresaContext::id() + 999,
            'status' => TrinksWebhookLog::STATUS_PROCESSADO,
            'motivo' => 'outra empresa',
        ]);
        TrinksWebhookLog::query()->create([
            'id_estabelecimento_trinks' => '9999',
            'status' => TrinksWebhookLog::STATUS_IGNORADO,
            'motivo' => 'outro estabelecimento',
        ]);

        $response = $this->getJson('/api/trinks/webhook-logs')->assertOk();
        $motivos = collect($response->json('data'))->pluck('motivo')->all();

        $this->assertEqualsCanonicalizing(
            ['da empresa', 'sem empresa, mesmo estabelecimento', 'outro estabelecimento'],
            $motivos,
        );

        $this->getJson('/api/trinks/webhook-logs?status=erro')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.motivo', 'sem empresa, mesmo estabelecimento');
    }

    public function test_importar_recebe_assistente_quando_modo_permite(): void
    {
        $this->ativarTrinks([
            'assistentes' => TrinksSyncModos::MODO_AMBOS,
        ]);
        $hoje = now()->toDateString();

        Http::fake(function (Request $request) use ($hoje) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/v1/agendamentos')) {
                $item = $this->itemTrinks(7777, 3, 'Barbeiro Com Assistente', 'Cliente Assistente', 'Servico Assistente', $hoje.'T19:00:00', 91, 92, 93);
                $item['assistenteId'] = 55;
                $item['assistente'] = ['id' => 55, 'nome' => 'Assistente Importada'];

                return Http::response([
                    'page' => 1,
                    'pageSize' => 50,
                    'totalPages' => 1,
                    'totalRecords' => 1,
                    'data' => [$item],
                ]);
            }

            if (str_contains($request->url(), '/v1/profissionais')) {
                return Http::response([
                    'page' => 1,
                    'totalPages' => 1,
                    'data' => [
                        ['id' => 91, 'nome' => 'Barbeiro Com Assistente', 'possuiAgenda' => true],
                        ['id' => 55, 'nome' => 'Assistente Importada', 'possuiAgenda' => false],
                    ],
                ]);
            }

            return Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200);
        });

        $this->postJson('/api/agendamentos/trinks/importar')->assertOk()->assertJsonPath('criados', 1);

        $this->assertDatabaseHas('assistentes', [
            'id_empresa' => EmpresaContext::id(),
            'nome' => 'Assistente Importada',
            'trinks_profissional_id' => 55,
        ]);

        $assistenteId = AssistenteModel::query()
            ->where('id_empresa', EmpresaContext::id())
            ->where('trinks_profissional_id', 55)
            ->value('id');

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 7777,
            'id_assistente' => $assistenteId,
        ]);
    }

    public function test_profissional_sem_agenda_na_trinks_vira_assistente_e_reclassifica_barbeiro(): void
    {
        $this->ativarTrinks([
            'assistentes' => TrinksSyncModos::MODO_AMBOS,
        ]);
        $hoje = now()->toDateString();

        BarbeiroModel::query()->create([
            'id_empresa' => EmpresaContext::id(),
            'nome' => 'Giovana Teste',
            'status_operacional' => 'offline',
            'status' => 'a',
            'trinks_profissional_id' => 787377,
        ]);

        Http::fake(function (Request $request) use ($hoje) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/v1/agendamentos')) {
                return Http::response([
                    'page' => 1,
                    'totalPages' => 1,
                    'data' => [
                        $this->itemTrinks(99001, 3, 'Giovana Teste', 'Cliente Assist Role', 'Servico Assist Role', $hoje.'T21:00:00', 787377, 201, 202),
                    ],
                ]);
            }

            if (str_contains($request->url(), '/v1/profissionais')) {
                return Http::response([
                    'page' => 1,
                    'totalPages' => 1,
                    'data' => [[
                        'id' => 787377,
                        'nome' => 'Giovana Teste',
                        'possuiAgenda' => false,
                        'funcao' => 'Assistente',
                    ]],
                ]);
            }

            return Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200);
        });

        $this->postJson('/api/agendamentos/trinks/importar')->assertOk()->assertJsonPath('criados', 1);

        $this->assertSoftDeleted('barbeiros', [
            'id_empresa' => EmpresaContext::id(),
            'trinks_profissional_id' => 787377,
        ]);
        $this->assertDatabaseHas('assistentes', [
            'id_empresa' => EmpresaContext::id(),
            'nome' => 'Giovana Teste',
            'trinks_profissional_id' => 787377,
        ]);

        $assistenteId = AssistenteModel::query()
            ->where('id_empresa', EmpresaContext::id())
            ->where('trinks_profissional_id', 787377)
            ->value('id');

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 99001,
            'id_barbeiro' => null,
            'id_assistente' => $assistenteId,
        ]);
    }

    public function test_override_no_body_prevalece_sobre_empresa(): void
    {
        $this->ativarTrinks([
            'agendamentos' => TrinksSyncModos::MODO_NENHUM,
        ]);
        $hoje = now()->toDateString();

        Http::fake(function (Request $request) use ($hoje) {
            if ($request->method() === 'GET' && str_contains($request->url(), '/v1/agendamentos')) {
                return Http::response([
                    'page' => 1,
                    'totalPages' => 1,
                    'data' => [
                        $this->itemTrinks(8888, 3, 'Override Barbeiro', 'Override Cliente', 'Override Servico', $hoje.'T20:00:00', 101, 102, 103),
                    ],
                ]);
            }

            return Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200);
        });

        $this->postJson('/api/agendamentos/trinks/importar', [
            'modos' => [
                'agendamentos' => TrinksSyncModos::MODO_RECEBER,
            ],
        ])->assertOk()->assertJsonPath('criados', 1);

        $this->assertDatabaseHas('agendamentos', [
            'trinks_agendamento_id' => 8888,
        ]);
    }

    /**
     * @param  array<string, string>  $modos
     */
    private function ativarTrinks(array $modos = []): void
    {
        Empresa::query()->find(EmpresaContext::id())->update([
            'trinks_ativo' => true,
            'trinks_estabelecimento_id' => '1253',
            'trinks_api_key' => 'segredo-teste',
            'trinks_sync_modos' => TrinksSyncModos::mesclar(null, $modos),
        ]);
    }

    private function ignorarAssinaturaSns(): void
    {
        $this->app->instance(VerifiesTrinksSnsSignature::class, new class implements VerifiesTrinksSnsSignature
        {
            public function assertValid(array $envelope): void {}
        });
    }

    private function fakeApi(int $agendamentoStatus = 201, int $agendamentoId = 71428): void
    {
        Http::fake(function (Request $request) use ($agendamentoStatus, $agendamentoId) {
            $url = $request->url();
            $metodo = $request->method();

            if (str_contains($url, '/v1/profissionais')) {
                return Http::response([
                    'page' => 1,
                    'pageSize' => 50,
                    'totalPages' => 1,
                    'totalRecords' => 1,
                    'data' => [['id' => 501, 'nome' => 'Rafael Costa', 'apelido' => null]],
                ]);
            }

            if (str_contains($url, '/v1/servicos')) {
                return Http::response([
                    'page' => 1,
                    'pageSize' => 50,
                    'totalPages' => 1,
                    'totalRecords' => 1,
                    'data' => [['id' => 301, 'nome' => 'Corte', 'duracaoEmMinutos' => 30, 'preco' => 45]],
                ]);
            }

            if (str_contains($url, '/v1/agendamentos') && $metodo === 'POST') {
                if ($agendamentoStatus !== 201) {
                    return Http::response([
                        'Message' => 'Invalid request.',
                        'Errors' => [[
                            'PropertyName' => 'ProfissionalId',
                            'ErrorMessage' => 'Profissional inativo.',
                        ]],
                    ], $agendamentoStatus);
                }

                return Http::response(['id' => $agendamentoId], 201);
            }

            if (str_contains($url, '/v1/clientes') && $metodo === 'POST') {
                return Http::response(['id' => 9001], 201);
            }

            return Http::response([
                'page' => 1,
                'pageSize' => 50,
                'totalPages' => 1,
                'totalRecords' => 0,
                'data' => [],
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadAgendamento(): array
    {
        $idEmpresa = EmpresaContext::id();

        return [
            'data' => now()->addDay()->toDateString(),
            'hora' => '16:00',
            'id_cliente' => ClienteModel::query()->where('id_empresa', $idEmpresa)->where('nome', 'Marcos Oliveira')->value('id'),
            'id_barbeiro' => BarbeiroModel::query()->where('id_empresa', $idEmpresa)->where('nome', 'Rafael Costa')->value('id'),
            'id_servico' => ServicoModel::query()->where('id_empresa', $idEmpresa)->where('nome', 'Corte')->value('id'),
            'observacoes' => 'Via teste',
            'status_agenda' => AgendamentoModel::STATUS_AGENDADO,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemTrinks(
        int $id,
        int $statusId,
        string $profissional,
        string $cliente,
        string $servico,
        string $inicio,
        int $profissionalId = 20,
        int $clienteId = 1,
        int $servicoId = 10,
        ?int $itemId = null,
    ): array {
        return [
            'id' => $itemId ?? $id,
            'status' => ['id' => $statusId, 'nome' => 'Status'],
            'cliente' => ['id' => $clienteId, 'nome' => $cliente],
            'servico' => ['id' => $servicoId, 'nome' => $servico],
            'profissional' => ['id' => $profissionalId, 'nome' => $profissional],
            'dataHoraInicio' => $inicio,
            'duracaoEmMinutos' => 30,
            'valor' => 45,
            'observacoesDoEstabelecimento' => null,
        ];
    }

    private function prepararWebhook(): void
    {
        $this->ativarTrinks();
        $this->ignorarAssinaturaSns();
        Http::fake(fn () => Http::response(['page' => 1, 'totalPages' => 1, 'data' => []], 200));
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    private function enviarEvento(string $messageId, array $evento): void
    {
        $this->postJson('/api/webhooks/trinks', $this->envelopeSns(
            $messageId,
            'Notification',
            json_encode($evento, JSON_THROW_ON_ERROR),
        ))->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function eventoAgendamento(int $tipo, int $agendamentoId, string $status = 'Confirmado'): array
    {
        return [
            'Action' => match ($tipo) {
                12 => 2,
                13 => 3,
                default => 1,
            },
            'TipoDeEvento' => $tipo,
            'IdDoEstabelecimento' => 1253,
            'IdDoClienteNoEstabelecimento' => 313603,
            'IdDoProfissionalNoEstabelecimento' => 14342,
            'IdDoServicoNoEstabelecimento' => 5233,
            'NomeDoServicoNoEstabelecimento' => 'Alisamento',
            'IdDoAgendamento' => $agendamentoId,
            'PrecoDoServicoNoAgendamento' => '100,00',
            'DuracaoDoAgendamento' => 40,
            'DataHoraInicioDoAgendamento' => '2026-12-01 16:00:00',
            'Observacao' => 'Teste',
            'Status' => $status,
            'NomeDoCliente' => 'Ágata Cristina',
            'TelefoneDoCliente' => [[
                'DDD' => '21',
                'Numero' => '999999999',
                'TelefoneCompleto' => '(21) 99999-9999',
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function envelopeSns(string $messageId, string $type, string $message, ?string $subscribeUrl = null): array
    {
        return [
            'Type' => $type,
            'MessageId' => $messageId,
            'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:trinks',
            'Message' => $message,
            'Timestamp' => '2026-11-05T12:00:00.000Z',
            'SignatureVersion' => '1',
            'Signature' => base64_encode('assinatura'),
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService.pem',
            'SubscribeURL' => $subscribeUrl,
            'Token' => 'token',
        ];
    }
}
