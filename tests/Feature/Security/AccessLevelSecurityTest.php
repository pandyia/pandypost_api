<?php

use App\Models\Access;
use App\Models\Role;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('régua de inadimplência (spec 025)', function () {
    it('o tenant não consegue se desbloquear: nível, inadimplência e dono da cobrança nunca vêm do request', function () {
        $user = createUserWithPermissions(['workspaces.update', 'workspaces.view', 'billing.manage']);
        $workspace = Workspace::withoutGlobalScopes()->find($user->currentAccess->workspace_id);
        $workspace->forceFill(['access_level' => 'grace'])->save();

        $this->withToken($user->test_token)->patchJson("/api/workspaces/{$workspace->uuid}", [
            'name' => 'Novo nome',
            'access_level' => 'full',
            'past_due_since' => null,
            'access_limits' => ['monthly_posts' => 9999],
            'billing_user_id' => 999,
        ]);

        $fresh = Workspace::allAccess()->find($workspace->id);
        expect($fresh->access_level)->toBe('grace')
            ->and($fresh->access_limits)->toBeNull()
            ->and($fresh->billing_user_id)->toBeNull();
    });

    it('a resposta do workspace não vaza limites, módulos, início da inadimplência nem o dono da cobrança', function () {
        $user = createUserWithPermissions(['workspaces.view']);

        $json = $this->withToken($user->test_token)->getJson('/api/workspaces')->assertOk()->getContent();

        expect($json)->not->toContain('past_due_since')
            ->not->toContain('access_limits')
            ->not->toContain('access_modules')
            ->not->toContain('billing_user_id');
    });

    it('conta limited não aceita escrita nem por rota de outro grupo (roles, users, accesses)', function () {
        $user = createUserWithPermissions(['roles.create', 'users.create', 'accesses.create']);
        Workspace::allAccess()->whereKey($user->currentAccess->workspace_id)->update(['access_level' => 'limited']);

        foreach (['roles', 'users', 'accesses'] as $route) {
            $this->withToken($user->test_token)->postJson("/api/{$route}", ['name' => 'x'])
                ->assertStatus(403)->assertJsonPath('error', 'account_limited');
        }
    });

    it('trocar para uma conta bloqueada não muda a conta corrente', function () {
        $user = createUserWithPermissions(['workspaces.view']);
        $other = Workspace::withoutGlobalScopes()->create(['name' => 'Alheia', 'is_personal_team' => false]);
        $other->forceFill(['access_level' => 'blocked'])->save();
        $role = Role::withoutGlobalScopes()->create(['name' => 'R', 'workspace_id' => $other->id]);
        Access::create(['user_id' => $user->id, 'role_id' => $role->id, 'workspace_id' => $other->id]);

        $this->withToken($user->test_token)->postJson("/api/workspaces/{$other->uuid}/switch")
            ->assertStatus(403)->assertJsonPath('error', 'account_blocked');

        expect($user->fresh()->access_id)->toBe($user->currentAccess->id);
    });
});
