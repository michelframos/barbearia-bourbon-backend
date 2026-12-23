<?php

namespace App\Modules\Trinks\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class TrinksWebhookLog extends Model
{
    use MassPrunable;

    public const STATUS_RECEBIDO = 'recebido';

    public const STATUS_PROCESSADO = 'processado';

    public const STATUS_IGNORADO = 'ignorado';

    public const STATUS_ERRO = 'erro';

    public const STATUS = [
        self::STATUS_RECEBIDO,
        self::STATUS_PROCESSADO,
        self::STATUS_IGNORADO,
        self::STATUS_ERRO,
    ];

    public const DIAS_RETENCAO = 30;

    protected $table = 'trinks_webhook_logs';

    protected $fillable = [
        'id_empresa',
        'id_estabelecimento_trinks',
        'sns_type',
        'message_id',
        'tipo_evento',
        'id_agendamento_trinks',
        'status',
        'motivo',
        'http_status',
        'erro',
        'payload',
        'headers',
        'ip',
        'duracao_ms',
    ];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'tipo_evento' => 'integer',
            'id_agendamento_trinks' => 'integer',
            'http_status' => 'integer',
            'duracao_ms' => 'integer',
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::DIAS_RETENCAO));
    }
}
