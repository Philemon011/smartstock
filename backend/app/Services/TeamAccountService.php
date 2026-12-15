<?php

namespace App\Services;

use App\Enums\TeamEventType;
use App\Enums\TenantRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class TeamAccountService
{
    /** Sans caractères ambigus (0/O, 1/I/l) : un mot de passe se dicte et se recopie. */
    private const PASSWORD_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const SUFFIX_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const MAX_PER_HOUR = 60;

    public function __construct(private readonly TeamEventRecorder $events)
    {
    }

    /**
     * Crée un compte pour une personne sans adresse email : identifiant interne et mot de passe provisoire.
     *
     * @return array{member: TenantUser, login: string, password: string}
     */
    public function create(string $name, TenantRole $role): array
    {
        $this->throttle();

        $result = DB::transaction(function () use ($name, $role): array {
            $this->lockTenant();

            $tenant = app(CurrentTenant::class)->tenant();
            $password = $this->temporaryPassword();
            $login = $this->uniqueLogin($name, $tenant);

            $user = User::create(['name' => $name, 'email' => $login, 'password' => $password]);
            $user->forceFill([
                'email_verified_at' => now(),
                'is_managed' => true,
                'must_change_password' => true,
            ])->save();

            $member = $tenant->memberships()->create(['user_id' => $user->id, 'role' => $role]);

            $this->events->record(TeamEventType::MemberCreated, $user->name, $login, $user->id, ['role' => $role->value]);

            return ['member' => $member->load('user'), 'login' => $login, 'password' => $password];
        });

        RateLimiter::hit($this->throttleKey(), 3600);

        return $result;
    }

    /**
     * Nouveau mot de passe provisoire pour un compte créé par l'entreprise. Les sessions ouvertes sont fermées.
     *
     * @return array{member: TenantUser, login: string, password: string}
     */
    public function resetPassword(TenantUser $member): array
    {
        return DB::transaction(function () use ($member): array {
            $this->lockTenant();
            $member->refresh()->load('user');

            $user = $member->user;

            if (! $user->is_managed) {
                throw new BusinessRuleException(
                    'Ce compte a une vraie adresse email : la personne peut choisir elle-même un nouveau mot de passe depuis la page de connexion (« Mot de passe oublié »).',
                    'member_not_managed',
                );
            }

            $password = $this->temporaryPassword();

            $user->forceFill([
                'password' => $password,
                'must_change_password' => true,
                'password_changed_at' => null,
            ])->setRememberToken(Str::random(60));
            $user->save();

            DB::table('sessions')->where('user_id', $user->id)->delete();

            $this->events->record(TeamEventType::PasswordReset, $user->name, $user->email, $user->id);

            return ['member' => $member, 'login' => $user->email, 'password' => $password];
        });
    }

    // ------------------------------------------------------------------ Outils

    private function temporaryPassword(): string
    {
        $length = max(12, (int) config('auth.password_min_length'));
        $length += (4 - $length % 4) % 4;
        $raw = '';

        for ($i = 0; $i < $length; $i++) {
            $raw .= self::PASSWORD_ALPHABET[random_int(0, strlen(self::PASSWORD_ALPHABET) - 1)];
        }

        return implode('-', str_split($raw, 4));
    }

    /**
     * « awa.sow.k7m@boutique-etoile.compte » : lisible, unique, et qui ne reçoit jamais de courrier.
     */
    private function uniqueLogin(string $name, Tenant $tenant): string
    {
        $base = Str::slug($name, '.');
        $base = $base === '' ? 'membre' : mb_substr($base, 0, 40);

        $domain = Str::slug($tenant->name);
        $domain = ($domain === '' ? 'equipe' : mb_substr($domain, 0, 30)).'.compte';

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $suffix = '';

            for ($i = 0; $i < 3; $i++) {
                $suffix .= self::SUFFIX_ALPHABET[random_int(0, strlen(self::SUFFIX_ALPHABET) - 1)];
            }

            $login = "{$base}.{$suffix}@{$domain}";

            if (! User::query()->where('email', $login)->exists()) {
                return $login;
            }
        }

        throw new BusinessRuleException(
            "Impossible de générer un identifiant unique pour cette personne. Réessayez.",
            'login_generation_failed',
        );
    }

    private function throttleKey(): string
    {
        return 'team-accounts|'.app(CurrentTenant::class)->id();
    }

    private function throttle(): void
    {
        $key = $this->throttleKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
            throw new ThrottleRequestsException(
                headers: ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }
    }

    private function lockTenant(): void
    {
        Tenant::query()->whereKey(app(CurrentTenant::class)->id())->lockForUpdate()->firstOrFail();
    }
}