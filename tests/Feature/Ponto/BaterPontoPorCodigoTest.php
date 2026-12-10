<?php

namespace Tests\Feature\Ponto;

use App\Models\User;
use App\Modules\Assistentes\Models\AssistenteModel;
use App\Modules\Barbeiros\Models\BarbeiroModel;
use App\Modules\Core\Support\EmpresaContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BaterPontoPorCodigoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $idEmpresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->user = User::query()->where('email', 'admin@email.com')->firstOrFail();
        $this->idEmpresa = EmpresaContext::id();
        Sanctum::actingAs($this->user);
    }

    public function test_rota_publica_responde_sem_autenticacao(): void
    {
        Sanctum::actingAs($this->user);
        $barbeiro = $this->barbeiroOffline();
        $barbeiro->update(['codigo_ponto' => '1234']);

        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/api/ponto/bater', [
            'codigo' => '1234',
        ]);

        $response->assertOk()
            ->assertJsonPath('tipo', 'barbeiro')
            ->assertJsonPath('acao', 'entrada')
            ->assertJsonPath('status_operacional', 'disponivel');
    }

    public function test_barbeiro_offline_vira_disponivel_e_depois_offline(): void
    {
        $barbeiro = $this->barbeiroOffline();
        $barbeiro->update(['codigo_ponto' => '4321']);

        $entrada = $this->postJson('/api/ponto/bater', ['codigo' => '4321']);
        $entrada->assertOk()
            ->assertJsonPath('tipo', 'barbeiro')
            ->assertJsonPath('id', $barbeiro->id)
            ->assertJsonPath('nome', $barbeiro->nome)
            ->assertJsonPath('acao', 'entrada')
            ->assertJsonPath('status_operacional', 'disponivel');

        $barbeiro->refresh();
        $this->assertSame('disponivel', $barbeiro->status_operacional);
        $this->assertNotNull($barbeiro->hora_entrada);

        $saida = $this->postJson('/api/ponto/bater', ['codigo' => '4321']);
        $saida->assertOk()
            ->assertJsonPath('acao', 'saida')
            ->assertJsonPath('status_operacional', 'offline');

        $barbeiro->refresh();
        $this->assertSame('offline', $barbeiro->status_operacional);
        $this->assertNull($barbeiro->hora_entrada);
    }

    public function test_assistente_offline_vira_livre_e_depois_offline(): void
    {
        $assistente = AssistenteModel::query()
            ->where('id_empresa', $this->idEmpresa)
            ->where('nome', 'Juliana Reis')
            ->firstOrFail();

        $assistente->update([
            'codigo_ponto' => '5555',
            'status_operacional' => 'offline',
            'hora_checkin' => null,
        ]);

        $entrada = $this->postJson('/api/ponto/bater', ['codigo' => '5555']);
        $entrada->assertOk()
            ->assertJsonPath('tipo', 'assistente')
            ->assertJsonPath('acao', 'entrada')
            ->assertJsonPath('status_operacional', 'livre');

        $assistente->refresh();
        $this->assertSame('livre', $assistente->status_operacional);
        $this->assertNotNull($assistente->hora_checkin);

        $saida = $this->postJson('/api/ponto/bater', ['codigo' => '5555']);
        $saida->assertOk()
            ->assertJsonPath('acao', 'saida')
            ->assertJsonPath('status_operacional', 'offline');

        $assistente->refresh();
        $this->assertSame('offline', $assistente->status_operacional);
        $this->assertNull($assistente->hora_checkin);
    }

    public function test_codigo_inexistente_retorna_422(): void
    {
        $response = $this->postJson('/api/ponto/bater', [
            'codigo' => '9999',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['codigo']);
    }

    public function test_codigo_duplicado_entre_barbeiro_e_assistente_e_rejeitado(): void
    {
        $barbeiro = $this->barbeiroOffline();
        $barbeiro->update(['codigo_ponto' => '7777']);

        $assistente = AssistenteModel::query()
            ->where('id_empresa', $this->idEmpresa)
            ->where('nome', 'Juliana Reis')
            ->firstOrFail();

        $response = $this->putJson("/api/assistentes/{$assistente->id}", [
            'codigo_ponto' => '7777',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['codigo_ponto']);
    }

    private function barbeiroOffline(): BarbeiroModel
    {
        return BarbeiroModel::query()
            ->where('id_empresa', $this->idEmpresa)
            ->where('nome', 'Marco Aurélio')
            ->firstOrFail();
    }
}
