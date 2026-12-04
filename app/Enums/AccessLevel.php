<?php

namespace App\Enums;

/**
 * Nível de acesso do workspace conforme a situação do pagamento (spec 025).
 */
enum AccessLevel: string
{
    case FULL = 'full';
    case GRACE = 'grace';
    case WARNING = 'warning';
    case LIMITED = 'limited';
    case BLOCKED = 'blocked';

    /** Nível pelo tempo (em dias inteiros) desde o início da inadimplência. */
    public static function forDaysPastDue(int $days): self
    {
        return match (true) {
            $days >= (int) config('billing.access.blocked_after_days') => self::BLOCKED,
            $days >= (int) config('billing.access.limited_after_days') => self::LIMITED,
            $days >= (int) config('billing.access.warning_after_days') => self::WARNING,
            default => self::GRACE,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::FULL => 'Em dia',
            self::GRACE => 'Carência',
            self::WARNING => 'Aviso',
            self::LIMITED => 'Somente leitura',
            self::BLOCKED => 'Bloqueada',
        };
    }

    /** Níveis de inadimplência (os que geram e-mail de mudança). */
    public function isDelinquent(): bool
    {
        return $this !== self::FULL;
    }
}
