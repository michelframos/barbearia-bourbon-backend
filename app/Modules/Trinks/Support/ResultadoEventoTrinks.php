<?php

namespace App\Modules\Trinks\Support;

use App\Modules\Trinks\Models\TrinksWebhookLog;

final class ResultadoEventoTrinks
{
    private function __construct(
        public readonly string $status,
        public readonly string $motivo,
        public readonly ?int $idEmpresa = null,
    ) {}

    public static function processado(string $motivo, int $idEmpresa): self
    {
        return new self(TrinksWebhookLog::STATUS_PROCESSADO, $motivo, $idEmpresa);
    }

    public static function ignorado(string $motivo, ?int $idEmpresa = null): self
    {
        return new self(TrinksWebhookLog::STATUS_IGNORADO, $motivo, $idEmpresa);
    }
}
