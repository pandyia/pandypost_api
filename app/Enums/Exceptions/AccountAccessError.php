<?php

namespace App\Enums\Exceptions;

use App\Contracts\ErrorEnumInterface;

enum AccountAccessError: string implements ErrorEnumInterface
{
    case ACCOUNT_BLOCKED = 'account_blocked';
    case ACCOUNT_LIMITED = 'account_limited';

    public function message(): string
    {
        return match ($this) {
            self::ACCOUNT_BLOCKED => 'Esta conta está bloqueada por pendência de pagamento. Regularize pelo sistema ou fale com o suporte.',
            self::ACCOUNT_LIMITED => 'Esta conta está em modo somente leitura por pendência de pagamento. Regularize o pagamento para voltar a editar.',
        };
    }

    public function httpCode(): int
    {
        return 403;
    }
}
