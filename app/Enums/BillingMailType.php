<?php

namespace App\Enums;

/**
 * E-mails de cobrança próprios (spec 025). O valor é a chave da trava diária.
 */
enum BillingMailType: string
{
    case RENEWAL_NOTICE = 'renewal_notice';
    case LEVEL_GRACE = 'level_grace';
    case LEVEL_WARNING = 'level_warning';
    case LEVEL_LIMITED = 'level_limited';
    case LEVEL_BLOCKED = 'level_blocked';
    case ACCESS_RESTORED = 'access_restored';
    case SUBSCRIPTION_CLOSED = 'subscription_closed';

    public static function forLevel(AccessLevel $level): ?self
    {
        return match ($level) {
            AccessLevel::GRACE => self::LEVEL_GRACE,
            AccessLevel::WARNING => self::LEVEL_WARNING,
            AccessLevel::LIMITED => self::LEVEL_LIMITED,
            AccessLevel::BLOCKED => self::LEVEL_BLOCKED,
            AccessLevel::FULL => null,
        };
    }
}
