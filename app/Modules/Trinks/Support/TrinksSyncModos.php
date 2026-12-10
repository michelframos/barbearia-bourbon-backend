<?php

namespace App\Modules\Trinks\Support;

final class TrinksSyncModos
{
    public const MODO_NENHUM = 'nenhum';

    public const MODO_ENVIAR = 'enviar';

    public const MODO_RECEBER = 'receber';

    public const MODO_AMBOS = 'ambos';

    public const ITEM_AGENDAMENTOS = 'agendamentos';

    public const ITEM_CLIENTES = 'clientes';

    public const ITEM_BARBEIROS = 'barbeiros';

    public const ITEM_ASSISTENTES = 'assistentes';

    public const ITEM_SERVICOS = 'servicos';

    /** @var list<string> */
    public const ITENS = [
        self::ITEM_AGENDAMENTOS,
        self::ITEM_CLIENTES,
        self::ITEM_BARBEIROS,
        self::ITEM_ASSISTENTES,
        self::ITEM_SERVICOS,
    ];

    /** @var list<string> */
    public const MODOS = [
        self::MODO_NENHUM,
        self::MODO_ENVIAR,
        self::MODO_RECEBER,
        self::MODO_AMBOS,
    ];

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            self::ITEM_AGENDAMENTOS => self::MODO_AMBOS,
            self::ITEM_CLIENTES => self::MODO_AMBOS,
            self::ITEM_BARBEIROS => self::MODO_AMBOS,
            self::ITEM_ASSISTENTES => self::MODO_ENVIAR,
            self::ITEM_SERVICOS => self::MODO_AMBOS,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $salvos
     * @param  array<string, mixed>|null  $override
     * @return array<string, string>
     */
    public static function mesclar(?array $salvos, ?array $override = null): array
    {
        $modos = self::defaults();

        foreach (self::ITENS as $item) {
            if (is_array($salvos) && isset($salvos[$item]) && is_string($salvos[$item]) && in_array($salvos[$item], self::MODOS, true)) {
                $modos[$item] = $salvos[$item];
            }
        }

        if (is_array($override)) {
            foreach (self::ITENS as $item) {
                if (isset($override[$item]) && is_string($override[$item]) && in_array($override[$item], self::MODOS, true)) {
                    $modos[$item] = $override[$item];
                }
            }
        }

        return $modos;
    }

    /**
     * @param  array<string, string>  $modos
     */
    public static function podeEnviar(array $modos, string $item): bool
    {
        $modo = $modos[$item] ?? self::defaults()[$item] ?? self::MODO_NENHUM;

        return in_array($modo, [self::MODO_ENVIAR, self::MODO_AMBOS], true);
    }

    /**
     * @param  array<string, string>  $modos
     */
    public static function podeReceber(array $modos, string $item): bool
    {
        $modo = $modos[$item] ?? self::defaults()[$item] ?? self::MODO_NENHUM;

        return in_array($modo, [self::MODO_RECEBER, self::MODO_AMBOS], true);
    }
}
