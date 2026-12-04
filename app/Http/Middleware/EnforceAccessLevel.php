<?php

namespace App\Http\Middleware;

use App\Enums\AccessLevel;
use App\Exceptions\AccountAccessException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Régua de inadimplência (spec 025): conta `blocked` recusa toda rota da conta (403 account_blocked);
 * conta `limited` fica só leitura (403 account_limited nas escritas). Super admin passa.
 *
 * Ficam de fora as rotas de regularização e as
 * que são do usuário, não da conta: sem elas o cliente não consegue pagar nem trocar de conta.
 */
class EnforceAccessLevel
{
    private const EXEMPT = [
        'api/billing/*',
        'api/notifications*',
        'api/notification-preferences',
        'api/me/*',
        'api/workspaces',
        'api/workspaces/*/switch',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->isSuperAdmin() || $this->isExempt($request)) {
            return $next($request);
        }

        $workspace = $user->resolveCurrentAccess()?->workspace;

        if (! $workspace) {
            return $next($request);
        }

        $level = AccessLevel::tryFrom((string) $workspace->access_level) ?? AccessLevel::BLOCKED;

        if ($level === AccessLevel::BLOCKED) {
            throw AccountAccessException::blocked();
        }

        if ($level === AccessLevel::LIMITED && ! $request->isMethodSafe()) {
            throw AccountAccessException::limited();
        }

        return $next($request);
    }

    private function isExempt(Request $request): bool
    {
        // Ver um workspace (GET) é do usuário: a escolha de conta lista inclusive os bloqueados.
        if ($request->isMethod('GET') && $request->is('api/workspaces/*')) {
            return true;
        }

        return $request->is(...self::EXEMPT);
    }
}
