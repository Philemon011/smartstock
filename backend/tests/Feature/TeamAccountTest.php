<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class TeamAccountTest extends TestCase
{
    use InteractsWithTenants;

    private const URL = '/api/v1/team/members';

    private const NEW_PASSWORD = 'Nouveau-mot-de-passe-2026';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);
    }

    // --------------------------------------------------------------- Outils

    private function createAccount(Tenant $tenant, User $actor, string $name = 'Awa Sow', string $role = 'seller'): TestResponse
    {
        $this->asMember($actor, $tenant);

        return $this->postJson(self::URL, ['name' => $name, 'role' => $role]);
    }

    private function membershipId(Tenant $tenant, User $user): string
    {
        return (string) TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('id');
    }

    /**
     * @return array{0: User, 1: string, 2: string} le compte créé, son identifiant et son mot de passe provisoire
     */
    private function managedUser(Tenant $tenant, User $actor, string $name = 'Awa Sow', string $role = 'seller'): array
    {
        $response = $this->createAccount($tenant, $actor, $name, $role)->assertCreated();

        $login = $response->json('credentials.login');

        return [User::query()->where('email', $login)->firstOrFail(), $login, $response->json('credentials.password')];
    }

    // ----------------------------------------------------- Droits, isolation

    public function test_only_owners_and_admins_can_create_accounts(): void
    {
        [$tenant, $owner] = $this->createTenant();

        $this->createAccount($tenant, $owner)->assertCreated();

        foreach ([TenantRole::StockManager, TenantRole::Seller, TenantRole::Viewer] as $role) {
            $this->createAccount($tenant, $this->addMember($tenant, $role))
                ->assertForbidden()
                ->assertJsonPath('message', "Seuls le propriétaire et les administrateurs peuvent gérer l'équipe.");
        }

        $admin = $this->addMember($tenant, TenantRole::Admin);

        $this->createAccount($tenant, $admin, 'Moussa Diallo', 'viewer')->assertCreated();

        foreach (['owner', 'admin'] as $role) {
            $this->createAccount($tenant, $admin, 'Autre Personne', $role)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['role' => 'Vous ne pouvez pas attribuer ce rôle.']);
        }
    }

    public function test_creation_requires_a_session_and_a_writable_company(): void
    {
        $this->postJson(self::URL, ['name' => 'Awa Sow', 'role' => 'seller'])->assertStatus(401);

        [$tenant, $owner] = $this->createTenant();
        $tenant->forceFill(['status' => 'expired'])->save();

        $this->createAccount($tenant, $owner)->assertForbidden();
    }

    public function test_validation_messages_are_explicit(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $this->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'name' => 'Indiquez le nom complet de la personne.',
                'role' => 'Choisissez le rôle de la personne.',
            ]);

        $this->postJson(self::URL, ['name' => 'A', 'role' => 'seller'])
            ->assertJsonValidationErrors(['name' => 'Le nom doit contenir au moins 2 caractères.']);

        $this->postJson(self::URL, ['name' => 'Awa Sow', 'role' => 'chef'])
            ->assertJsonValidationErrors(['role' => "Ce rôle n'est pas valide."]);
    }

    // -------------------------------------------------------------- Création

    public function test_an_account_is_created_with_an_internal_login_and_a_temporary_password(): void
    {
        [$tenant, $owner] = $this->createTenant();

        $response = $this->createAccount($tenant, $owner, '  Awa    Sow ', 'seller')->assertCreated();

        $login = $response->json('credentials.login');
        $password = $response->json('credentials.password');

        $this->assertMatchesRegularExpression('/^awa\.sow\.[a-z2-9]{3}@entreprise-a\.compte$/', $login);
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{4}(-[A-HJKMNP-Z2-9]{4})+$/', $password);
        $this->assertGreaterThanOrEqual(12, strlen(str_replace('-', '', $password)));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response
            ->assertJsonPath('data.user.name', 'Awa Sow')
            ->assertJsonPath('data.user.email', $login)
            ->assertJsonPath('data.role', 'seller')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.account_type', 'managed')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.can.reset_password', true);

        $user = User::query()->where('email', $login)->firstOrFail();

        $this->assertTrue($user->is_managed);
        $this->assertTrue($user->must_change_password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->password_changed_at);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertNotSame($password, $user->password);
        $this->assertSame(TenantRole::Seller, TenantUser::query()->where('tenant_id', $tenant->id)->where('user_id', $user->id)->firstOrFail()->role);

        $event = DB::table('tenant_member_events')->where('type', 'member_created')->first();

        $this->assertSame($login, $event->subject_email);
        $this->assertSame(['role' => 'seller'], json_decode($event->data, true));
        $this->assertStringNotContainsString($password, (string) json_encode($event));

        Notification::assertNothingSent();
    }

    public function test_logins_are_unique_and_accents_are_handled(): void
    {
        [$tenant, $owner] = $this->createTenant();

        $first = $this->createAccount($tenant, $owner, 'Éloïse Mensah')->assertCreated()->json('credentials.login');
        $second = $this->createAccount($tenant, $owner, 'Éloïse Mensah')->assertCreated()->json('credentials.login');

        $this->assertStringStartsWith('eloise.mensah.', $first);
        $this->assertNotSame($first, $second);
        $this->assertSame(2, User::query()->where('is_managed', true)->count());
    }

    public function test_the_new_person_can_sign_in_and_must_change_the_password(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$user, $login, $password] = $this->managedUser($tenant, $owner);

        $this->flushSession();
        $this->defaultHeaders = [];

        $this->withHeaders(['Referer' => 'http://localhost:3000'])
            ->postJson('/api/v1/auth/login', ['email' => $login, 'password' => $password, 'remember' => false])
            ->assertOk()
            ->assertJsonPath('user.email', $login)
            ->assertJsonPath('user.must_change_password', true)
            ->assertJsonPath('memberships.0.role', 'seller');

        $this->assertNotNull($user->fresh()->last_login_at);

        $this->asMember($user, $tenant);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.must_change_password', true);

        foreach (['/api/v1/dashboard', '/api/v1/articles', '/api/v1/sales', '/api/v1/company-profile'] as $url) {
            $this->getJson($url)
                ->assertForbidden()
                ->assertJsonPath('code', 'password_change_required')
                ->assertJsonPath('message', "Vous devez d'abord choisir un nouveau mot de passe.");
        }

        $this->postJson('/api/v1/sales', [])->assertForbidden()->assertJsonPath('code', 'password_change_required');
    }

    // ----------------------------------------------- Changement du mot de passe

    public function test_changing_the_password_unlocks_the_account_and_closes_other_sessions(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$user, , $password] = $this->managedUser($tenant, $owner);

        DB::table('sessions')->insert([
            'id' => 'autre-appareil',
            'user_id' => $user->id,
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        $this->asMember($user, $tenant);

        $this->postJson('/api/v1/auth/password/change', ['current_password' => $password, 'password' => self::NEW_PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', false);

        $fresh = $user->fresh();

        $this->assertFalse($fresh->must_change_password);
        $this->assertNotNull($fresh->password_changed_at);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertFalse(Hash::check($password, $fresh->password));
        $this->assertSame(0, DB::table('sessions')->where('id', 'autre-appareil')->count());

        $this->getJson('/api/v1/dashboard')->assertOk();
    }

    public function test_password_change_validation(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$user, , $password] = $this->managedUser($tenant, $owner);

        $this->asMember($user, $tenant);
        $url = '/api/v1/auth/password/change';

        $this->postJson($url, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'current_password' => 'Saisissez votre mot de passe actuel.',
                'password' => 'Choisissez un mot de passe.',
            ]);

        $this->postJson($url, ['current_password' => 'mauvais-mot-de-passe', 'password' => self::NEW_PASSWORD])
            ->assertJsonValidationErrors(['current_password' => 'Le mot de passe actuel est incorrect.']);

        $this->postJson($url, ['current_password' => $password, 'password' => $password])
            ->assertJsonValidationErrors(['password' => "Le nouveau mot de passe doit être différent de l'actuel."]);

        $this->postJson($url, ['current_password' => $password, 'password' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_anyone_can_change_their_own_password(): void
    {
        [$tenant, $owner] = $this->createTenant();

        $this->asMember($owner, $tenant);

        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'mot-de-passe-test-123', 'password' => self::NEW_PASSWORD])
            ->assertOk();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $owner->fresh()->password));
        $this->assertFalse($owner->fresh()->must_change_password);

        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'mot-de-passe-test-123', 'password' => 'Autre-mot-de-passe-2027'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);
    }

    public function test_changing_the_password_requires_a_session(): void
    {
        $this->postJson('/api/v1/auth/password/change', ['current_password' => 'x', 'password' => self::NEW_PASSWORD])
            ->assertStatus(401);
    }

    // ---------------------------------------------------------- Réinitialisation

    public function test_an_admin_can_reset_the_password_of_a_managed_account(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$user, $login, $password] = $this->managedUser($tenant, $owner);

        $this->postJson('/api/v1/auth/password/change', ['current_password' => $password, 'password' => self::NEW_PASSWORD]);
        $this->asMember($user, $tenant);
        $this->postJson('/api/v1/auth/password/change', ['current_password' => $password, 'password' => self::NEW_PASSWORD])->assertOk();

        DB::table('sessions')->insert(['id' => 'ouverte', 'user_id' => $user->id, 'payload' => 'x', 'last_activity' => time()]);

        $this->asMember($owner, $tenant);

        $response = $this->postJson(self::URL.'/'.$this->membershipId($tenant, $user).'/reset-password')->assertOk();

        $new = $response->json('credentials.password');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($login, $response->json('credentials.login'));
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{4}(-[A-HJKMNP-Z2-9]{4})+$/', $new);
        $this->assertNotSame($password, $new);

        $fresh = $user->fresh();

        $this->assertTrue(Hash::check($new, $fresh->password));
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertNull($fresh->password_changed_at);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->assertSame(['member_created', 'password_reset'], DB::table('tenant_member_events')->orderBy('created_at')->orderBy('id')->pluck('type')->all());

        $this->asMember($user->fresh(), $tenant);
        $this->getJson('/api/v1/dashboard')->assertForbidden()->assertJsonPath('code', 'password_change_required');
    }

    public function test_the_reset_follows_the_team_hierarchy(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $admin = $this->addMember($tenant, TenantRole::Admin);
        $otherAdmin = $this->addMember($tenant, TenantRole::Admin);
        $adminAccount = $this->managedUser($tenant, $owner, 'Chef Équipe', 'admin')[0];
        [$seller] = $this->managedUser($tenant, $owner, 'Awa Sow', 'seller');

        $this->asMember($admin, $tenant);

        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $adminAccount).'/reset-password')
            ->assertForbidden()
            ->assertJsonPath('message', 'Un administrateur ne peut pas modifier un propriétaire ou un autre administrateur.');
        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $otherAdmin).'/reset-password')->assertForbidden();
        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $owner).'/reset-password')->assertForbidden();

        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $seller).'/reset-password')->assertOk();

        $this->asMember($seller, $tenant);
        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $seller).'/reset-password')->assertForbidden();

        $this->asMember($this->addMember($tenant, TenantRole::Seller), $tenant);
        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $seller).'/reset-password')->assertForbidden();
    }

    public function test_a_real_account_cannot_be_reset_by_an_admin(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $seller = $this->addMember($tenant, TenantRole::Seller);

        $this->asMember($owner, $tenant);

        $this->postJson(self::URL.'/'.$this->membershipId($tenant, $seller).'/reset-password')
            ->assertStatus(409)
            ->assertJsonPath('code', 'member_not_managed');

        $this->assertFalse(Hash::check('x', $seller->fresh()->password));
        $this->assertSame(0, DB::table('tenant_member_events')->where('type', 'password_reset')->count());
    }

    public function test_each_company_only_resets_its_own_members(): void
    {
        [$tenantA, $ownerA] = $this->createTenant('a');
        [$tenantB, $ownerB] = $this->createTenant('b');
        [$foreign] = $this->managedUser($tenantB, $ownerB);

        $this->asMember($ownerA, $tenantA);

        $this->postJson(self::URL.'/'.$this->membershipId($tenantB, $foreign).'/reset-password')->assertNotFound();
    }

    // ------------------------------------------------------------- Liste, mail

    public function test_the_team_list_tells_managed_accounts_apart(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$managed] = $this->managedUser($tenant, $owner);
        $this->addMember($tenant, TenantRole::Viewer);

        $this->asMember($owner, $tenant);

        $members = collect($this->getJson('/api/v1/team')->assertOk()->json('data'))->keyBy('user.email');

        $this->assertSame('managed', $members[$managed->email]['account_type']);
        $this->assertTrue($members[$managed->email]['can']['reset_password']);
        $this->assertTrue($members[$managed->email]['must_change_password']);

        $this->assertSame('standard', $members[$owner->email]['account_type']);
        $this->assertFalse($members[$owner->email]['can']['reset_password']);

        $standard = $members->first(fn (array $member) => $member['role'] === 'viewer');

        $this->assertSame('standard', $standard['account_type']);
        $this->assertFalse($standard['can']['reset_password']);
    }

    public function test_no_email_is_ever_sent_to_a_managed_account(): void
    {
        [$tenant, $owner] = $this->createTenant();
        [$managed, $login] = $this->managedUser($tenant, $owner);
        $standard = $this->addMember($tenant, TenantRole::Seller);

        $this->flushSession();
        $this->defaultHeaders = [];

        $this->withHeaders(['Referer' => 'http://localhost:3000'])
            ->postJson('/api/v1/auth/forgot-password', ['email' => $login])
            ->assertStatus(202);

        Notification::assertNothingSent();

        $this->withHeaders(['Referer' => 'http://localhost:3000'])
            ->postJson('/api/v1/auth/forgot-password', ['email' => $standard->email])
            ->assertStatus(202);

        Notification::assertSentTo($standard, ResetPassword::class);
        Notification::assertNotSentTo($managed, ResetPassword::class);
    }
} 