<?php

namespace App\Services\Billing;

use App\Enums\BillingMailType;
use App\Models\Access;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\BillingAccessNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * E-mails de cobrança próprios para o owner do workspace (quem fez o checkout), spec 025.
 *
 * - Saem depois do commit da mudança que os motivou.
 * - Uma vez por workspace + tipo + dia (índice único em `billing_mail_logs`).
 */
class BillingMailService
{
    public function send(Workspace $workspace, BillingMailType $type, array $data = []): void
    {
        DB::afterCommit(function () use ($workspace, $type, $data) {
            $user = $this->recipient($workspace);

            if (! $user) {
                return;
            }

            $claimed = DB::table('billing_mail_logs')->insertOrIgnore([
                'workspace_id' => $workspace->id,
                'type' => $type->value,
                'sent_on' => now()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (! $claimed) {
                return;
            }

            try {
                $user->notify(new BillingAccessNotification($type, $workspace->name, $data));
            } catch (Throwable $e) {
                // Libera a trava para a próxima tentativa do dia.
                DB::table('billing_mail_logs')
                    ->where('workspace_id', $workspace->id)
                    ->where('type', $type->value)
                    ->where('sent_on', now()->toDateString())
                    ->delete();

                report($e);
            }
        });
    }

    /** Quem iniciou o checkout; sem registro, o primeiro acesso (criador) do workspace. */
    public function recipient(Workspace $workspace): ?User
    {
        $userId = $workspace->billing_user_id
            ?? Access::withoutGlobalScopes()->where('workspace_id', $workspace->id)->orderBy('id')->value('user_id');

        return $userId ? User::withoutGlobalScopes()->find($userId) : null;
    }
}
