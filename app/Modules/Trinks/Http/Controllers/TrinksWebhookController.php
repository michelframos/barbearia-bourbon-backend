<?php

namespace App\Modules\Trinks\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Trinks\Contracts\VerifiesTrinksSnsSignature;
use App\Modules\Trinks\Exceptions\TrinksApiException;
use App\Modules\Trinks\Models\TrinksWebhookEvento;
use App\Modules\Trinks\Models\TrinksWebhookLog;
use App\Modules\Trinks\Services\TrinksSnsSignatureVerifier;
use App\Modules\Trinks\Services\TrinksWebhookLogger;
use App\Modules\Trinks\UseCases\AplicarEventoAgendamentoTrinksUseCase;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

class TrinksWebhookController extends Controller
{
    public function __construct(
        private readonly VerifiesTrinksSnsSignature $verifier,
        private readonly TrinksSnsSignatureVerifier $urls,
        private readonly AplicarEventoAgendamentoTrinksUseCase $aplicar,
        private readonly TrinksWebhookLogger $logger,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $inicio = hrtime(true);
        $log = $this->logger->iniciar($request);

        try {
            return $this->processar($request, $log, $inicio);
        } catch (Throwable $exception) {
            $this->logger->finalizar(
                $log,
                $inicio,
                TrinksWebhookLog::STATUS_ERRO,
                'Exceção ao processar o webhook.',
                500,
                erro: $exception,
            );

            throw $exception;
        }
    }

    private function processar(Request $request, TrinksWebhookLog $log, int|float $inicio): JsonResponse
    {
        $envelope = $request->json()->all();
        $tipo = (string) ($envelope['Type'] ?? '');
        $evento = $this->evento($envelope);

        $this->logger->identificar($log, $envelope, $evento);

        if (! in_array($tipo, ['SubscriptionConfirmation', 'Notification'], true)) {
            $motivo = $envelope === []
                ? 'Corpo vazio ou não é JSON.'
                : "Tipo de envelope SNS não tratado: '{$tipo}'.";

            return $this->concluir($log, $inicio, TrinksWebhookLog::STATUS_IGNORADO, $motivo);
        }

        try {
            $this->verifier->assertValid($envelope);
        } catch (TrinksApiException $exception) {
            $this->logger->finalizar(
                $log,
                $inicio,
                TrinksWebhookLog::STATUS_ERRO,
                $exception->getMessage(),
                403,
                erro: $exception,
            );

            return response()->json(['message' => $exception->getMessage()], 403);
        }

        if ($tipo === 'SubscriptionConfirmation') {
            $url = (string) ($envelope['SubscribeURL'] ?? '');
            $this->urls->assertSnsUrl($url, 'SubscribeURL');
            $resposta = Http::timeout(15)->get($url);

            if (! $resposta->successful()) {
                return $this->concluir(
                    $log,
                    $inicio,
                    TrinksWebhookLog::STATUS_ERRO,
                    "Falha ao confirmar inscrição SNS (HTTP {$resposta->status()}).",
                );
            }

            return $this->concluir($log, $inicio, TrinksWebhookLog::STATUS_PROCESSADO, 'Inscrição SNS confirmada.');
        }

        $messageId = (string) ($envelope['MessageId'] ?? '');

        if ($messageId === '') {
            return $this->concluir($log, $inicio, TrinksWebhookLog::STATUS_IGNORADO, 'Notificação sem MessageId.');
        }

        if (TrinksWebhookEvento::query()->where('message_id', $messageId)->exists()) {
            return $this->concluir($log, $inicio, TrinksWebhookLog::STATUS_IGNORADO, 'Mensagem já processada (duplicada).');
        }

        if ($evento === null) {
            return $this->concluir($log, $inicio, TrinksWebhookLog::STATUS_IGNORADO, 'Campo Message não é um JSON válido.');
        }

        $resultado = $this->aplicar->execute($evento);

        try {
            TrinksWebhookEvento::query()->create([
                'message_id' => $messageId,
                'tipo_evento' => isset($evento['TipoDeEvento']) ? (int) $evento['TipoDeEvento'] : null,
                'id_agendamento_trinks' => isset($evento['IdDoAgendamento']) ? (int) $evento['IdDoAgendamento'] : null,
            ]);
        } catch (QueryException $exception) {
            if (! $this->duplicado($exception)) {
                throw $exception;
            }
        }

        return $this->concluir($log, $inicio, $resultado->status, $resultado->motivo, $resultado->idEmpresa);
    }

    private function concluir(
        TrinksWebhookLog $log,
        int|float $inicio,
        string $status,
        string $motivo,
        ?int $idEmpresa = null,
    ): JsonResponse {
        $this->logger->finalizar($log, $inicio, $status, $motivo, 200, $idEmpresa);

        return response()->json(['ok' => true]);
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>|null
     */
    private function evento(array $envelope): ?array
    {
        $bruto = $envelope['Message'] ?? null;

        if (is_array($bruto)) {
            return $bruto;
        }

        if (! is_string($bruto) || $bruto === '') {
            return null;
        }

        $evento = json_decode($bruto, true);

        return is_array($evento) ? $evento : null;
    }

    private function duplicado(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;

        return $sqlState === '23000';
    }
}
