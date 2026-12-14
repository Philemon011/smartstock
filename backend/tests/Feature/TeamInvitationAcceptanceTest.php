<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TeamInvitationAcceptanceTest extends TestCase
{
    use InteractsWithTenants;

    private const INVITATIONS = '/api/v1/invitations';

    private const PASSWORD = 'mot-de-passe-test-123';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    }

    // --------------------------------------------------------------- Outils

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

    /**
     * @return array{0: string, 1: string} le lien reçu par email et l'identifiant de l'invitation
     */
    private function invite(Tenant $tenant, User $actor, string $email, string $role = 'seller'): array
    {
        $this->asMember($actor, $tenant);

        $id = $this->postJson('/api/v1/team/invitations', ['email' => $email, 'role' => $role])
            ->assertCreated()
            ->json('data.id');

        return [$this->tokenSentTo($email), $id];
    }

    private function asGuest(): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->defaultHeaders = [];

        return $this->withHeaders(['Referer' => 'http://localhost:3000']);
    }

    private function asUser(User $user): static
    {
        $this->asGuest();

        return $this->actingAs($user)->withHeaders(['Referer' => 'http://localhost:3000']);
    }

    private function existingUser(string $email): User
    {
        $user = User::create(['name' => 'Personne existante', 'email' => $email, 'password' => self::PASSWORD]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function url(string $token, string $suffix = ''): string
    {
        return self::INVITATIONS."/{$token}{$suffix}";
    }

    /**
     * @return array<string, string>
     */
    private function account(): array
    {
        return ['name' => 'Awa Sow', 'password' => self::PASSWORD];
    }

    // ---------------------------------------------------------- Consultation

    public function test_a_valid_link_shows_what_the_invitee_needs(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$token] = $this->invite($tenant, $owner, 'nouvelle@exemple.com', 'seller');

        $this->asGuest()->getJson($this->url($token))
            ->assertOk()
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.tenant_name', $tenant->name)
            ->assertJsonPath('data.role', 'seller')
            ->assertJsonPath('data.role_label', 'Vendeur')
            ->assertJsonPath('data.email', 'nouvelle@exemple.com')
            ->assertJsonPath('data.inviter_name', $owner->name)
            ->assertJsonPath('data.account_exists', false);
    }

    public function test_the_page_knows_when_the_invitee_already_has_an_account(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->existingUser('deja@exemple.com');
        [$token] = $this->invite($tenant, $owner, 'deja@exemple.com');

        $this->asGuest()->getJson($this->url($token))
            ->assertOk()
            ->assertJsonPath('data.account_exists', true);
    }

    public function test_an_unknown_link_is_not_valid(): void
    {
        $this->asGuest();

                foreach ([str_repeat('a', 48), 'court', '%20'] as $token) {
            $this->getJson($this->url($token))
                ->assertNotFound()
                ->assertJsonPath('code', 'invitation_not_found')
                ->assertJsonPath('message', "Ce lien d'invitation n'est pas valide.");
        }

        $this->postJson($this->url(str_repeat('a', 48), '/accept'), $this->account())->assertNotFound();
    }

    public function test_used_revoked_and_expired_links_reveal_almost_nothing(): void
    {
        [$tenant, $owner] = $this->createTenant();

        [$revoked, $revokedId] = $this->invite($tenant, $owner, 'annulee@exemple.com');
        $this->deleteJson("/api/v1/team/invitations/{$revokedId}")->assertNoContent();

        [$used] = $this->invite($tenant, $owner, 'utilisee@exemple.com');
        $this->asGuest()->postJson($this->url($used, '/accept'), $this->account())->assertOk();

        [$expired] = $this->invite($tenant, $owner, 'expiree@exemple.com');
        $this->travel(8)->days();

        $this->asGuest();

        $this->getJson($this->url($revoked))->assertOk()
            ->assertJsonPath('data.status', 'revoked')
            ->assertJsonMissingPath('data.tenant_name')
            ->assertJsonMissingPath('data.email');

        $this->getJson($this->url($used))->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonMissingPath('data.tenant_name');

        $this->getJson($this->url($expired))->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.tenant_name', $tenant->name)
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.role');
    }

    // --------------------------------------------- Acceptation sans compte

    public function test_a_new_person_creates_an_account_joins_the_team_and_is_signed_in(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$token, $invitationId] = $this->invite($tenant, $owner, 'nouvelle@exemple.com', 'seller');

        $response = $this->asGuest()
            ->postJson($this->url($token, '/accept'), ['name' => '  Awa    Sow ', 'password' => self::PASSWORD, 'role' => 'owner'])
            ->assertOk();

        $response
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.me.user.email', 'nouvelle@exemple.com')
            ->assertJsonPath('data.me.user.name', 'Awa Sow')
            ->assertJsonCount(1, 'data.me.memberships')
            ->assertJsonPath('data.me.memberships.0.role', 'seller')
            ->assertJsonPath('data.me.memberships.0.abilities.sell', true)
            ->assertJsonPath('data.me.memberships.0.abilities.manage_team', false)
            ->assertJsonPath('data.me.memberships.0.tenant.id', $tenant->id);

        $user = User::query()->where('email', 'nouvelle@exemple.com')->firstOrFail();

        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->last_login_at);
        $this->assertSame(
            TenantRole::Seller,
            TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $user->id)->firstOrFail()->role,
        );
        $this->assertAuthenticated('web');

        $invitation = DB::table('tenant_invitations')->where('id', $invitationId)->first();

        $this->assertNotNull($invitation->accepted_at);
        $this->assertSame($user->id, $invitation->accepted_by);

        $event = DB::table('tenant_member_events')->where('type', 'invitation_accepted')->first();

        $this->assertSame($tenant->id, $event->tenant_id);
        $this->assertSame('nouvelle@exemple.com', $event->subject_email);
        $this->assertSame($user->id, $event->actor_id);
        $this->assertSame(['role' => 'seller'], json_decode($event->data, true));
    }

    public function test_the_account_fields_are_validated_with_explicit_messages(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$token] = $this->invite($tenant, $owner, 'nouvelle@exemple.com');

        $this->asGuest();

        $this->postJson($this->url($token, '/accept'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'name' => 'Indiquez votre nom complet.',
                'password' => 'Choisissez un mot de passe.',
            ]);

        $this->postJson($this->url($token, '/accept'), ['name' => 'A', 'password' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name' => 'Votre nom doit contenir au moins 2 caractères.', 'password']);

        $this->assertSame(0, User::query()->where('email', 'nouvelle@exemple.com')->count());
        $this->assertNull(DB::table('tenant_invitations')->value('accepted_at'));

        $this->postJson($this->url($token, '/accept'), $this->account())->assertOk();
    }

    public function test_a_link_works_only_once(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$token] = $this->invite($tenant, $owner, 'nouvelle@exemple.com');

        $this->asGuest()->postJson($this->url($token, '/accept'), $this->account())->assertOk();

        $this->asGuest()->postJson($this->url($token, '/accept'), $this->account())
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_used')
            ->assertJsonPath('message', 'Cette invitation a déjà été utilisée.');

        $this->assertSame(1, User::query()->where('email', 'nouvelle@exemple.com')->count());
        $this->assertSame(2, TenantUser::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_a_revoked_or_expired_link_cannot_be_accepted(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$revoked, $revokedId] = $this->invite($tenant, $owner, 'annulee@exemple.com');
        $this->deleteJson("/api/v1/team/invitations/{$revokedId}")->assertNoContent();

        [$expired] = $this->invite($tenant, $owner, 'expiree@exemple.com');

        $this->asGuest()->postJson($this->url($revoked, '/accept'), $this->account())
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_revoked')
            ->assertJsonPath('message', 'Cette invitation a été annulée. Demandez-en une nouvelle à la personne qui vous a invité.');

        $this->travel(8)->days();

        $this->asGuest()->postJson($this->url($expired, '/accept'), $this->account())
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_expired')
            ->assertJsonPath('message', 'Cette invitation a expiré. Demandez-en une nouvelle à la personne qui vous a invité.');

        $this->assertSame(0, User::query()->whereIn('email', ['annulee@exemple.com', 'expiree@exemple.com'])->count());
    }

    public function test_a_guest_cannot_use_a_link_for_an_address_that_already_has_an_account(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->existingUser('deja@exemple.com');
        [$token] = $this->invite($tenant, $owner, 'deja@exemple.com');

        $this->asGuest()->postJson($this->url($token, '/accept'), $this->account())
            ->assertStatus(409)
            ->assertJsonPath('code', 'account_exists')
            ->assertJsonPath('message', "Un compte existe déjà pour cette adresse : connectez-vous pour accepter l'invitation.");

        $this->assertSame(0, TenantUser::query()->where('tenant_id', $tenant->id)->where('role', 'seller')->count());
    }

    // ------------------------------------------- Acceptation avec un compte

    public function test_a_signed_in_person_with_the_right_address_joins_in_one_click(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $person = $this->existingUser('deja@exemple.com');
        [$token] = $this->invite($tenant, $owner, 'deja@exemple.com', 'viewer');

        $this->asUser($person)->postJson($this->url($token, '/accept'))
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonCount(1, 'data.me.memberships')
            ->assertJsonPath('data.me.memberships.0.role', 'viewer');

        $this->assertSame(
            TenantRole::Viewer,
            TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $person->id)->firstOrFail()->role,
        );
        $this->assertSame('Personne existante', $person->fresh()->name);
    }

    public function test_a_person_signed_in_with_another_address_is_refused(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $other = $this->existingUser('autre@exemple.com');
        [$token] = $this->invite($tenant, $owner, 'invitee@exemple.com');

        $this->asUser($other)->postJson($this->url($token, '/accept'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_wrong_account')
            ->assertJsonPath('message', "Cette invitation est destinée à invitee@exemple.com. Vous êtes connecté avec un autre compte : déconnectez-vous, puis ouvrez de nouveau le lien.");

        $this->assertSame(0, TenantUser::query()->where('user_id', $other->id)->count());
        $this->assertNull(DB::table('tenant_invitations')->value('accepted_at'));
    }

    public function test_someone_who_already_belongs_to_the_company_cannot_accept_again(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $person = $this->existingUser('deja@exemple.com');
        [$token] = $this->invite($tenant, $owner, 'deja@exemple.com');

        $tenant->memberships()->create(['user_id' => $person->id, 'role' => TenantRole::Seller]);

        $this->asUser($person)->postJson($this->url($token, '/accept'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_member')
            ->assertJsonPath('message', 'Vous faites déjà partie de cette entreprise.');

        $this->assertSame(1, TenantUser::query()->where('user_id', $person->id)->count());
    }

    public function test_a_person_can_belong_to_several_companies(): void
    {
        [$tenantA, $ownerA] = $this->createTenant('a');
        [$tenantB] = $this->createTenant('b');

        $person = User::query()->where('email', 'proprietaire-b@example.com')->firstOrFail();
        $person->forceFill(['email_verified_at' => now()])->save();

        [$token] = $this->invite($tenantA, $ownerA, $person->email, 'stock_manager');

        $this->asUser($person)->postJson($this->url($token, '/accept'))
            ->assertOk()
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonCount(2, 'data.me.memberships');

        $roles = TenantUser::query()->where('user_id', $person->id)->pluck('role', 'tenant_id')->all();

        $this->assertSame(TenantRole::Owner, $roles[$tenantB->id]);
        $this->assertSame(TenantRole::StockManager, $roles[$tenantA->id]);
    }

    // ------------------------------------------------------------ Sécurité

    public function test_an_invitation_from_someone_who_lost_the_right_to_invite_is_refused(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);

        [$token] = $this->invite($tenant, $admin, 'nouvelle@exemple.com', 'viewer');

        $adminMembership = (string) TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $admin->id)->value('id');

        $this->asMember($owner, $tenant);
        $this->deleteJson("/api/v1/team/members/{$adminMembership}")->assertNoContent();

        $this->asGuest()->getJson($this->url($token))->assertOk()->assertJsonPath('data.status', 'valid');

        $this->asGuest()->postJson($this->url($token, '/accept'), $this->account())
            ->assertStatus(409)
            ->assertJsonPath('code', 'invitation_invalid');

        $this->assertSame(0, User::query()->where('email', 'nouvelle@exemple.com')->count());
    }

    public function test_an_owner_can_invite_another_owner(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$token] = $this->invite($tenant, $owner, 'associe@exemple.com', 'owner');

        $this->asGuest()->postJson($this->url($token, '/accept'), $this->account())
            ->assertOk()
            ->assertJsonPath('data.me.memberships.0.role', 'owner')
            ->assertJsonPath('data.me.memberships.0.abilities.manage_team', true);
    }

    public function test_the_attempts_are_limited(): void
    {
        $this->asGuest();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson($this->url(str_repeat('a', 48), '/accept'), $this->account())->assertNotFound();
        }

        $this->postJson($this->url(str_repeat('a', 48), '/accept'), $this->account())
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
    }
}