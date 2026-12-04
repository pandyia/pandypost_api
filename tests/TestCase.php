<?php

namespace Tests;

use App\Models\Workspace;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A régua de inadimplência (spec 025) bloqueia workspace sem assinatura. Nos testes o workspace
        // nasce `full` para não exigir uma assinatura em cada cenário; os testes da régua definem o nível
        // que querem (e o recálculo da assinatura continua valendo).
        Workspace::creating(function (Workspace $workspace) {
            if (! $workspace->isDirty('access_level')) {
                $workspace->access_level = 'full';
            }
        });
    }
}
