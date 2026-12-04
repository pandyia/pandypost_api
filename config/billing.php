<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Régua de inadimplência (spec 025). Sempre ativa.
    |--------------------------------------------------------------------------
    */
    'access' => [
        // Dias de inadimplência para cada nível da régua.
        'warning_after_days' => 3,
        'limited_after_days' => 7,
        'blocked_after_days' => 14,

        // Antecedência do aviso de próxima cobrança.
        'renewal_notice_days' => 5,
    ],
];
