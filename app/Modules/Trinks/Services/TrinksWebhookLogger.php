<?php

namespace App\Modules\Trinks\Services;

use App\Modules\Trinks\Models\TrinksWebhookLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

class TrinksWebhookLogger
{
    private const CANAL = 'trinks_webhook';

    public function iniciar(Request $request): TrinksWebhookLog
    {
        $log = new TrinksWebhookLog([
            'status' => TrinksWebhookLog::STATUS_RECEBIDO,
            'payload' => $request->getContent(),
            'headers' => $this->headers($request),
            'ip' => $request->ip(),
        ]);

        $this->canal()->info('Webhook Trinks recebido', [
            'ip' => $log->ip,
            'headers' => $log->headers,
            'payload' => $log->payload,
        ]);

        $this->salvar($log);

        return $log;
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @param  array<string, mixed>|null  $evento
     */
    public function identificar(TrinksWebhookLog $log, array $envelope, ?array $evento): void
    {
        $log->sns_type = isset($envelope['Type']) ? Str::limit((string) $envelope['Type'], 250, '') : null;
        $log->message_id = isset($envelope['MessageId']) ? Str::limit((string) $envelope['MessageId'], 250, '') : null;

        if ($evento === null) {
            return;
        }

        $log->id_estabelecimento_trinks = isset($evento['IdDoEstabelecimento'])
            ? Str::limit((string) $evento['IdDoEstabelecimento'], 250, '')
            : null;
        $log->tipo_evento = isset($evento['TipoDeEvento']) ? (int) $evento['TipoDeEvento'] : null;
        $log->id_agendamento_trinks = isset($evento['IdDoAgendamento']) ? (int) $evento['IdDoAgendamento'] : null;
    }

    public function finalizar(
        TrinksWebhookLog $log,
        int|float $inicioNs,
        string $status,
        ?string $motivo,
        int $httpStatus,
        ?int $idEmpresa = null,
        ?Throwable $erro = null,
    ): void {
        $log->status = $status;
        $log->motivo = $motivo !== null ? Str::limit($motivo, 250) : null;
        $log->http_status = $httpStatus;
        $log->duracao_ms = (int) round((hrtime(true) - $inicioNs) / 1_000_000);

        if ($idEmpresa !== null) {
            $log->id_empresa = $idEmpresa;
        }

        if ($erro !== null) {
            $log->erro = sprintf(
                '%s: %s em %s:%d',
                $erro::class,
                $erro->getMessage(),
                $erro->getFile(),
                $erro->getLine(),
            );
        }

        $contexto = [
            'id' => $log->id,
            'status' => $log->status,
            'motivo' => $log->motivo,
            'http_status' => $log->http_status,
            'sns_type' => $log->sns_type,
            'message_id' => $log->message_id,
            'estabelecimento' => $log->id_estabelecimento_trinks,
            'tipo_evento' => $log->tipo_evento,
            'id_agendamento_trinks' => $log->id_agendamento_trinks,
            'id_empresa' => $log->id_empresa,
            'duracao_ms' => $log->duracao_ms,
        ];

        if ($erro !== null) {
            $this->canal()->error('Webhook Trinks com erro', $contexto + ['erro' => $log->erro]);
        } else {
            $this->canal()->info('Webhook Trinks finalizado', $contexto);
        }

        $this->salvar($log);
    }

    private function salvar(TrinksWebhookLog $log): void
    {
        try {
            $log->save();
        } catch (Throwable $exception) {
            $this->canal()->error('Falha ao gravar log do webhook Trinks no banco', [
                'erro' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $nome => $valores) {
            if (str_starts_with($nome, 'x-amz-sns-') || in_array($nome, ['content-type', 'user-agent'], true)) {
                $headers[$nome] = implode(', ', $valores);
            }
        }

        return $headers;
    }

    private function canal(): LoggerInterface
    {
        return Log::channel(self::CANAL);
    }
}
