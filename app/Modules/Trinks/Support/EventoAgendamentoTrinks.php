<?php

namespace App\Modules\Trinks\Support;

enum EventoAgendamentoTrinks: int
{
    case Inclusao = 11;
    case Alteracao = 12;
    case Exclusao = 13;

    public function action(): int
    {
        return match ($this) {
            self::Inclusao => 1,
            self::Alteracao => 2,
            self::Exclusao => 3,
        };
    }

    /**
     * @param  array<string, mixed>  $evento
     */
    public static function fromPayload(array $evento): ?self
    {
        $tipo = self::tryFrom(self::inteiro($evento['TipoDeEvento'] ?? null));

        if ($tipo === null || $tipo->action() !== self::inteiro($evento['Action'] ?? null)) {
            return null;
        }

        return $tipo;
    }

    private static function inteiro(mixed $valor): int
    {
        return is_int($valor) || (is_string($valor) && ctype_digit($valor)) ? (int) $valor : 0;
    }
}
