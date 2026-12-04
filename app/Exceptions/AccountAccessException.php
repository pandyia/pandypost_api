<?php

namespace App\Exceptions;

use App\Enums\Exceptions\AccountAccessError;

class AccountAccessException extends BaseException
{
    public static function blocked(): self
    {
        return static::make(AccountAccessError::ACCOUNT_BLOCKED);
    }

    public static function limited(): self
    {
        return static::make(AccountAccessError::ACCOUNT_LIMITED);
    }
}
