<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use InteractsWithTenants;

    private const TEAM = '/api/v1/team';

    private const INVITATIONS = '/api/v1/team/invitations';

    private const EVENTS = '/api/v1/team/events';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    // --------------------------------------------------------------- Outils

    private function invite(string $email, string $role = 'seller'): TestResponse
    {
        return $this->postJson(self::INVITATIONS, ['email' => $email, 'role' => $role]);
    }

    /** Le lien n'existe que dans l'email : on le relit dans la notification envoyée. */
    private function tokenSentTo(string $email): string
    {
        $token = null;

        Notification::assertSentOnDemand(
            TeamInvitationNotification::class,
            function (TeamInvitationNotification $notification, array $channels, object $notifiable) use ($email, &$token): bool {
                if (($notifiable->routes['mail'] ?? null) === $email) {
                    $token = $notification->token;

                    return true;
                }

                return false;
            },
        );

        return (string) $token;
    }

    private function membershipId(Tenant $tenant, User $user): string
    {
        return (string) TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');
    }

    private function memberUrl(string $id, string $suffix = ''): string
    {
        return self::TEAM."/members/{$id}{$suffix}";
    }

    /**
     * @return list<string>
     */
    private function eventTypes(): array
    {
        return DB::table('tenant_member_events')->orderBy('created_at')->orderBy('id')->pluck('type')->all();
    }

    // ----------------------------------------------------- Droits, isolation

    public function test_the_team_is_reserved_to_owners_and_admins(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);
        $this->getJson(self::TEAM)->assertOk();

        foreach ([TenantRole::StockManager, TenantRole::Seller, TenantRole::Viewer] as $role) {
            $this->asMember($this->addMember($tenant, $role), $tenant);

            $this->getJson(self::TEAM)
                ->assertForbidden()
                ->assertJsonPath('message', "Seuls le propriétaire et les administrateurs peuvent gérer l'équipe.");
            $this->getJson(self::INVITATIONS)->assertForbidden();
            $this->getJson(self::EVENTS)->assertForbidden();
            $this->invite('nouveau@exemple.com')->assertForbidden();
        }

        $this->asMember($this->addMember($tenant, TenantRole::Admin), $tenant);

        $this->getJson(self::TEAM)->assertOk();
        $this->getJson(self::INVITATIONS)->assertOk();
        $this->getJson(self::EVENTS)->assertOk();
    }

    public function test_each_company_only_sees_and_touches_its_own_team(): void
    {
        [$tenantA, $ownerA] = $this->createTenant('a');
        [$tenantB, $ownerB] = $this->createTenant('b');

        $this->asMember($ownerB, $tenantB);
        $foreignMember = $this->membershipId($tenantB, $this->addMember($tenantB, TenantRole::Seller));
        $this->invite('autre@exemple.com')->assertCreated();
        $foreignInvitation = (string) DB::table('tenant_invitations')->value('id');

        $this->asMember($ownerA, $tenantA);

        $this->getJson(self::TEAM)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::INVITATIONS)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::EVENTS)->assertOk()->assertJsonPath('meta.total', 0);

        $this->patchJson($this->memberUrl($foreignMember), ['role' => 'viewer'])->assertNotFound();
        $this->postJson($this->memberUrl($foreignMember, '/suspend'))->assertNotFound();
        $this->postJson($this->memberUrl($foreignMember, '/reactivate'))->assertNotFound();
        $this->deleteJson($this->memberUrl($foreignMember))->assertNotFound();
        $this->postJson(self::INVITATIONS."/{$foreignInvitation}/resend")->assertNotFound();
        $this->deleteJson(self::INVITATIONS."/{$foreignInvitation}")->assertNotFound();
    }

    public function test_the_team_requires_a_session_and_a_writable_company(): void
    {
        $this->getJson(self::TEAM)->assertStatus(401);

        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $tenant->forceFill(['status' => 'expired'])->save();

        $this->getJson(self::TEAM)
            ->assertOk()
            ->assertJsonPath('meta.can.invite', false)
            ->assertJsonPath('data.0.can.change_role', false);
        $this->invite('nouveau@exemple.com')->assertForbidden();
    }

    // --------------------------------------------------------------- Liste

    public function test_the_list_shows_members_in_order_with_what_each_viewer_may_do(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);
        $this->addMember($tenant, TenantRole::Seller);
        $this->asMember($owner, $tenant);

        $response = $this->getJson(self::TEAM)->assertOk();

        $this->assertSame(['owner', 'admin', 'seller'], $response->json('data.*.role'));
        $this->assertSame(['Propriétaire', 'Administrateur', 'Vendeur'], $response->json('data.*.role_label'));
        $this->assertSame(['owner', 'admin', 'stock_manager', 'seller', 'viewer'], $response->json('meta.assignable_roles.*.value'));

        $response
            ->assertJsonPath('meta.can.invite', true)
            ->assertJsonPath('data.0.is_self', true)
            ->assertJsonPath('data.0.user.email', $owner->email)
            ->assertJsonPath('data.0.user.last_login_at', null)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.status_label', 'Actif')
            ->assertJsonPath('data.0.can.change_role', false)
            ->assertJsonPath('data.0.can.remove', false)
            ->assertJsonPath('data.1.is_self', false)
            ->assertJsonPath('data.1.can.change_role', true)
            ->assertJsonPath('data.1.can.suspend', true)
            ->assertJsonPath('data.1.can.reactivate', false)
            ->assertJsonPath('data.1.can.remove', true);

        $this->asMember($admin, $tenant);

        $asAdmin = $this->getJson(self::TEAM)->assertOk();

        $this->assertSame(['stock_manager', 'seller', 'viewer'], $asAdmin->json('meta.assignable_roles.*.value'));
        $asAdmin
            ->assertJsonPath('data.0.can.change_role', false)
            ->assertJsonPath('data.1.is_self', true)
            ->assertJsonPath('data.1.can.change_role', false)
            ->assertJsonPath('data.2.can.change_role', true)
            ->assertJsonPath('data.2.can.remove', true);
    }

    // ---------------------------------------------------------- Invitations

    public function test_an_invitation_is_created_and_the_link_is_sent_by_email(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $response = $this->invite('  Nouveau@Exemple.COM ', 'seller')->assertCreated();

        $response
            ->assertJsonPath('data.email', 'nouveau@exemple.com')
            ->assertJsonPath('data.role', 'seller')
            ->assertJsonPath('data.role_label', 'Vendeur')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.invited_by', $owner->name)
            ->assertJsonPath('data.send_count', 1)
            ->assertJsonPath('data.can.resend', true)
            ->assertJsonPath('data.can.revoke', true);

        $this->assertTrue(Carbon::parse($response->json('data.expires_at'))->between(now()->addDays(6)->addHours(23), now()->addDays(7)->addMinute()));

        $token = $this->tokenSentTo('nouveau@exemple.com');

        $this->assertSame(48, strlen($token));
        $this->assertSame(hash('sha256', $token), DB::table('tenant_invitations')->value('token_hash'));
        $this->assertNotSame($token, DB::table('tenant_invitations')->value('token_hash'));
        $this->assertSame(['invitation_sent'], $this->eventTypes());

        $this->getJson(self::INVITATIONS)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'nouveau@exemple.com');
    }

    public function test_invitation_validation_messages(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);
        $this->asMember($owner, $tenant);

        $this->postJson(self::INVITATIONS, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'email' => "Indiquez l'adresse email de la personne à inviter.",
                'role' => 'Choisissez le rôle de la personne invitée.',
            ]);

        $this->invite('pas-un-email')
            ->assertJsonValidationErrors(['email' => "Cette adresse email n'est pas valide. Exemple : collaborateur@exemple.com"]);

        $this->invite('nouveau@exemple.com', 'chef')
            ->assertJsonValidationErrors(['role' => "Ce rôle n'est pas valide."]);

        $this->invite($seller->email)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Cette personne fait déjà partie de votre équipe.']);

        $this->invite('nouveau@exemple.com')->assertCreated();
        $this->invite('Nouveau@Exemple.com', 'viewer')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Une invitation est déjà en attente pour cette adresse. Renvoyez-la depuis la liste des invitations.']);

        $this->asMember($this->addMember($tenant, TenantRole::Admin), $tenant);

        foreach (['owner', 'admin'] as $role) {
            $this->invite('autre@exemple.com', $role)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['role' => 'Vous ne pouvez pas attribuer ce rôle.']);
        }

        $this->invite('autre@exemple.com', 'stock_manager')->assertCreated();
    }

    public function test_an_expired_invitation_is_replaced_by_a_new_one(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $this->invite('nouveau@exemple.com', 'seller')->assertCreated();
        $first = $this->tokenSentTo('nouveau@exemple.com');

        $this->travel(8)->days();

        $this->getJson(self::INVITATIONS)->assertJsonPath('data.0.status', 'expired');

        $this->invite('nouveau@exemple.com', 'viewer')->assertCreated()->assertJsonPath('data.role', 'viewer');

        $this->assertNotSame($first, $this->tokenSentTo('nouveau@exemple.com'));
        $this->assertSame(1, DB::table('tenant_invitations')->whereNull('revoked_at')->count());
        $this->assertSame(1, DB::table('tenant_invitations')->whereNotNull('revoked_at')->count());
        $this->getJson(self::INVITATIONS)->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'pending');
    }

    public function test_an_invitation_can_be_resent_with_a_new_link(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $id = $this->invite('nouveau@exemple.com')->assertCreated()->json('data.id');
        $first = $this->tokenSentTo('nouveau@exemple.com');
        $url = self::INVITATIONS."/{$id}/resend";

        $this->postJson($url)
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_too_soon')
            ->assertJsonPath('message', "Cette invitation vient d'être envoyée : patientez une minute avant de la renvoyer.");

        $this->travel(2)->minutes();

        $this->postJson($url)->assertOk()->assertJsonPath('data.send_count', 2);

        $second = $this->tokenSentTo('nouveau@exemple.com');

        $this->assertNotSame($first, $second);
        $this->assertSame(hash('sha256', $second), DB::table('tenant_invitations')->value('token_hash'));
        $this->assertSame(['invitation_sent', 'invitation_resent'], $this->eventTypes());
    }

    public function test_an_invitation_can_be_revoked_and_the_hierarchy_applies(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);
        $this->asMember($owner, $tenant);

        $adminInvitation = $this->invite('admin-futur@exemple.com', 'admin')->assertCreated()->json('data.id');
        $sellerInvitation = $this->invite('vendeur-futur@exemple.com', 'seller')->assertCreated()->json('data.id');

        $this->asMember($admin, $tenant);

        $this->deleteJson(self::INVITATIONS."/{$adminInvitation}")
            ->assertForbidden()
            ->assertJsonPath('message', "Un administrateur ne peut pas gérer l'invitation d'un propriétaire ou d'un administrateur.");
        $this->postJson(self::INVITATIONS."/{$adminInvitation}/resend")->assertForbidden();

        $this->deleteJson(self::INVITATIONS."/{$sellerInvitation}")->assertNoContent();
        $this->deleteJson(self::INVITATIONS."/{$sellerInvitation}")->assertNotFound();
        $this->postJson(self::INVITATIONS."/{$sellerInvitation}/resend")->assertNotFound();

        $this->getJson(self::INVITATIONS)->assertJsonCount(1, 'data');

        $this->assertContains('invitation_revoked', $this->eventTypes());
    }

    public function test_invitations_are_limited_per_hour(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        for ($i = 1; $i <= 30; $i++) {
            $this->invite("personne{$i}@exemple.com")->assertCreated();
        }

                $blocked = $this->invite('personne31@exemple.com')->assertStatus(429)->assertHeader('Retry-After');

        $this->assertStringStartsWith('Trop de tentatives.', (string) $blocked->json('message'));
        $this->assertSame(30, DB::table('tenant_invitations')->count());
    }

    // ------------------------------------------------------------- Rôles

    public function test_an_owner_can_change_roles_and_the_change_is_recorded(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);
        $this->asMember($owner, $tenant);

        $id = $this->membershipId($tenant, $seller);

        $this->patchJson($this->memberUrl($id), ['role' => 'stock_manager'])
            ->assertOk()
            ->assertJsonPath('data.role', 'stock_manager')
            ->assertJsonPath('data.role_label', 'Gestionnaire de stock');

        $this->assertSame(TenantRole::StockManager, TenantUser::query()->find($id)->role);

        $event = DB::table('tenant_member_events')->where('type', 'member_role_changed')->first();

        $this->assertSame(['from' => 'seller', 'to' => 'stock_manager'], json_decode($event->data, true));
        $this->assertSame($seller->email, $event->subject_email);

        $this->patchJson($this->memberUrl($id), ['role' => 'stock_manager'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role' => 'Cette personne a déjà ce rôle.']);
        $this->patchJson($this->memberUrl($id), ['role' => 'chef'])
            ->assertJsonValidationErrors(['role' => "Ce rôle n'est pas valide."]);
        $this->patchJson($this->memberUrl($id), [])
            ->assertJsonValidationErrors(['role' => 'Choisissez le nouveau rôle.']);
    }

    public function test_an_owner_can_name_another_owner_and_demote_him(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $other = $this->addMember($tenant, TenantRole::Admin);
        $this->asMember($owner, $tenant);

        $id = $this->membershipId($tenant, $other);

        $this->patchJson($this->memberUrl($id), ['role' => 'owner'])->assertOk()->assertJsonPath('data.role', 'owner');
        $this->patchJson($this->memberUrl($id), ['role' => 'seller'])->assertOk()->assertJsonPath('data.role', 'seller');
    }

    public function test_nobody_can_change_their_own_access(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $self = $this->membershipId($tenant, $owner);
        $message = 'Vous ne pouvez pas modifier votre propre accès.';

        $this->patchJson($this->memberUrl($self), ['role' => 'seller'])->assertForbidden()->assertJsonPath('message', $message);
        $this->postJson($this->memberUrl($self, '/suspend'))->assertForbidden()->assertJsonPath('message', $message);
        $this->deleteJson($this->memberUrl($self))->assertForbidden()->assertJsonPath('message', $message);
    }

    public function test_admins_cannot_touch_owners_or_other_admins_nor_promote(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);
        $otherAdmin = $this->addMember($tenant, TenantRole::Admin);
        $seller = $this->addMember($tenant, TenantRole::Seller);

        $this->asMember($admin, $tenant);

        $message = 'Un administrateur ne peut pas modifier un propriétaire ou un autre administrateur.';

        foreach ([$owner, $otherAdmin] as $target) {
            $id = $this->membershipId($tenant, $target);

            $this->patchJson($this->memberUrl($id), ['role' => 'viewer'])->assertForbidden()->assertJsonPath('message', $message);
            $this->postJson($this->memberUrl($id, '/suspend'))->assertForbidden();
            $this->deleteJson($this->memberUrl($id))->assertForbidden();
        }

        $sellerId = $this->membershipId($tenant, $seller);

        $this->patchJson($this->memberUrl($sellerId), ['role' => 'admin'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role' => 'Vous ne pouvez pas attribuer ce rôle.']);
        $this->patchJson($this->memberUrl($sellerId), ['role' => 'viewer'])->assertOk()->assertJsonPath('data.role', 'viewer');
    }

    // ------------------------------------------- Suspension, retrait

    public function test_a_suspended_member_loses_access_immediately_and_gets_it_back(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);
        $id = $this->membershipId($tenant, $seller);

        $this->asMember($seller, $tenant);
        $this->getJson('/api/v1/dashboard')->assertOk();

        $this->asMember($owner, $tenant);

        $this->postJson($this->memberUrl($id, '/suspend'))
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.status_label', 'Suspendu')
            ->assertJsonPath('data.can.suspend', false)
            ->assertJsonPath('data.can.reactivate', true);

        $this->postJson($this->memberUrl($id, '/suspend'))
            ->assertStatus(409)->assertJsonPath('code', 'member_already_suspended');

        $this->asMember($seller, $tenant);
        $this->getJson('/api/v1/dashboard')->assertForbidden();

        $this->asMember($owner, $tenant);

        $this->postJson($this->memberUrl($id, '/reactivate'))->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson($this->memberUrl($id, '/reactivate'))
            ->assertStatus(409)->assertJsonPath('code', 'member_already_active');

        $this->asMember($seller, $tenant);
        $this->getJson('/api/v1/dashboard')->assertOk();

        $this->assertSame(['member_suspended', 'member_reactivated'], $this->eventTypes());
    }

    public function test_a_removed_member_loses_access_but_keeps_the_account(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);
        $id = $this->membershipId($tenant, $seller);

        $this->asMember($owner, $tenant);

        $this->deleteJson($this->memberUrl($id))->assertNoContent();

        $this->assertSame(0, TenantUser::query()->where('user_id', $seller->id)->count());
        $this->assertNotNull(User::query()->find($seller->id));
        $this->getJson(self::TEAM)->assertJsonCount(1, 'data');

        $this->asMember($seller, $tenant);
        $this->getJson('/api/v1/dashboard')->assertForbidden();

        $this->assertSame(['member_removed'], $this->eventTypes());
    }

    public function test_owners_can_remove_admins_but_the_last_owner_is_protected(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);
        $this->asMember($owner, $tenant);

        $this->deleteJson($this->memberUrl($this->membershipId($tenant, $admin)))->assertNoContent();

        $suspended = $this->addMember($tenant, TenantRole::Owner);
        $this->postJson($this->memberUrl($this->membershipId($tenant, $suspended), '/suspend'))->assertOk();

        $this->asMember($suspended, $tenant);
        $this->getJson(self::TEAM)->assertForbidden();

        // Un second propriétaire suspendu ne compte pas : le seul propriétaire actif reste protégé par la base.
        $this->expectException(QueryException::class);

        DB::table('tenant_user')->where('user_id', $owner->id)->update(['role' => 'seller']);
    }

    // ------------------------------------------------------------ Historique

    public function test_the_history_describes_what_happened_newest_first(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);
        $this->asMember($owner, $tenant);

        $this->invite('nouveau@exemple.com')->assertCreated();
        $this->patchJson($this->memberUrl($this->membershipId($tenant, $seller)), ['role' => 'stock_manager'])->assertOk();

        $response = $this->getJson(self::EVENTS)->assertOk();

        $response
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.type', 'member_role_changed')
            ->assertJsonPath('data.0.description', 'Propriétaire a a changé le rôle de Membre seller : Vendeur → Gestionnaire de stock.')
            ->assertJsonPath('data.0.actor', $owner->name)
            ->assertJsonPath('data.1.type', 'invitation_sent')
            ->assertJsonPath('data.1.description', 'Propriétaire a a invité nouveau@exemple.com comme Vendeur.');
    }

    // ------------------------------------------------- Dernière connexion

    public function test_login_records_the_last_login_date(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $owner->forceFill(['email_verified_at' => now()])->save();

        $this->assertNull($owner->fresh()->last_login_at);

        $this->flushSession();

        $this->withHeaders(['Referer' => 'http://localhost:3000'])
            ->postJson('/api/v1/auth/login', ['email' => $owner->email, 'password' => 'mot-de-passe-test-123', 'remember' => false])
            ->assertOk();

        $this->assertNotNull($owner->fresh()->last_login_at);
    }

    // ------------------------------------------------ Garde-fous PostgreSQL

    public function test_the_history_cannot_be_changed(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);
        $this->invite('nouveau@exemple.com')->assertCreated();

        $this->expectException(QueryException::class);

        DB::table('tenant_member_events')->update(['type' => 'member_removed']);
    }

    public function test_the_history_cannot_be_deleted(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);
        $this->invite('nouveau@exemple.com')->assertCreated();

        $this->expectException(QueryException::class);

        DB::table('tenant_member_events')->delete();
    }

    public function test_the_database_allows_a_single_pending_invitation_per_email(): void
    {
        [$tenant, $owner] = $this->createTenant();

        $row = fn (string $hash): array => [
            'id' => (string) Str::ulid(),
            'tenant_id' => $tenant->id,
            'email' => 'nouveau@exemple.com',
            'role' => 'seller',
            'token_hash' => $hash,
            'invited_by' => $owner->id,
            'expires_at' => now()->addDays(7),
            'last_sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('tenant_invitations')->insert($row(str_repeat('a', 64)));

        $this->expectException(QueryException::class);

        DB::table('tenant_invitations')->insert($row(str_repeat('b', 64)));
    }
}