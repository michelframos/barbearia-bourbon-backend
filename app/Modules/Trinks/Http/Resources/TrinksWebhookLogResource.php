<?php

namespace App\Modules\Trinks\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Trinks\Models\TrinksWebhookLog
 */
class TrinksWebhookLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'motivo' => $this->motivo,
            'erro' => $this->erro,
            'http_status' => $this->http_status,
            'sns_type' => $this->sns_type,
            'message_id' => $this->message_id,
            'tipo_evento' => $this->tipo_evento,
            'id_agendamento_trinks' => $this->id_agendamento_trinks,
            'id_estabelecimento_trinks' => $this->id_estabelecimento_trinks,
            'payload' => $this->payload,
            'headers' => $this->headers,
            'ip' => $this->ip,
            'duracao_ms' => $this->duracao_ms,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
