<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Contas que já têm assinatura aberta entram como `full` (não perdem acesso na virada).
     * As demais ficam `blocked`, o padrão da coluna. Limites e inadimplência são completados
     * por `php artisan billing:reevaluate`.
     */
    public function up(): void
    {
        $open = DB::table('subscriptions')
            ->whereIn('stripe_status', ['active', 'trialing', 'past_due'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->pluck('workspace_id');

        DB::table('workspaces')->whereIn('id', $open)->update(['access_level' => 'full']);
    }

    public function down(): void
    {
        // Dados derivados: nada a desfazer.
    }
};
