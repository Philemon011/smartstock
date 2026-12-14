<?php

namespace App\Services;

use App\Enums\TeamEventType;
use App\Enums\TenantRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TeamInvitationService
{
    private const MAX_PER_HOUR = 30;

    private const RESEND_DELAY_SECONDS = 60;

    public function __construct(private readonly TeamEventRecorder $events)
    {
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function invite(string $email, TenantRole $role): TenantInvitation
    {
        $this->throttle();

        [$invitation, $token] = DB::transaction(function () use ($email, $role): array {
            $this->lockTenant();
            $this->assertNotMember($email);

            $existing = TenantInvitation::query()->pending()->where('email', $email)->first();

            if ($existing !== null) {
                if (! $existing->isExpired()) {
                    throw ValidationException::withMessages([
                        'email' => 'Une invitation est déjà en attente pour cette adresse. Renvoyez-la depuis la liste des invitations.',
                    ]);
                }

                // Une invitation expirée ne bloque jamais : elle est remplacée.
                $existing->forceFill(['revoked_at' => now(), 'revoked_by' => auth()->id()])->save();
            }

            $token = Str::random(48);

            $invitation = (new TenantInvitation)->forceFill([
                'tenant_id' => app(CurrentTenant::class)->id(),
                'email' => $email,
                'role' => $role,
                'token_hash' => self::hash($token),
                'invited_by' => auth()->id(),
                'expires_at' => $this->expiry(),
                'last_sent_at' => now(),
                'send_count' => 1,
            ]);
            $invitation->save();

            $this->events->record(TeamEventType::InvitationSent, null, $email, null, ['role' => $role->value]);

            return [$invitation, $token];
        });

        RateLimiter::hit($this->throttleKey(), 3600);

        $this->send($invitation, $token);

        return $invitation->load('inviter:id,name');
    }

    public function resend(TenantInvitation $invitation): TenantInvitation
    {
        [$invitation, $token] = DB::transaction(function () use ($invitation): array {
            $this->lockTenant();
            $invitation->refresh();

            if (! $invitation->isPending()) {
                throw new BusinessRuleException("Cette invitation n'est plus en attente.", 'invitation_not_pending');
            }

            if ($invitation->last_sent_at->gt(now()->subSeconds(self::RESEND_DELAY_SECONDS))) {
                throw new BusinessRuleException(
                    "Cette invitation vient d'être envoyée : patientez une minute avant de la renvoyer.",
                    'invitation_too_soon',
                );
            }

            $token = Str::random(48);

            $invitation->forceFill([
                'token_hash' => self::hash($token),
                'expires_at' => $this->expiry(),
                'last_sent_at' => now(),
                'send_count' => $invitation->send_count + 1,
            ])->save();

            $this->events->record(TeamEventType::InvitationResent, null, $invitation->email, null, [
                'role' => $invitation->role->value,
            ]);

            return [$invitation, $token];
        });

        $this->send($invitation, $token);

        return $invitation->load('inviter:id,name');
    }

    public function revoke(TenantInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $this->lockTenant();
            $invitation->refresh();

            if (! $invitation->isPending()) {
                throw new BusinessRuleException("Cette invitation n'est plus en attente.", 'invitation_not_pending');
            }

            $invitation->forceFill(['revoked_at' => now(), 'revoked_by' => auth()->id()])->save();

            $this->events->record(TeamEventType::InvitationRevoked, null, $invitation->email, null, [
                'role' => $invitation->role->value,
            ]);
        });
    }

    // ------------------------------------------------------------------ Outils

    private function assertNotMember(string $email): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return;
        }

        $isMember = TenantUser::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('user_id', $user->id)
            ->exists();

        if ($isMember) {
            throw ValidationException::withMessages(['email' => 'Cette personne fait déjà partie de votre équipe.']);
        }
    }

    private function send(TenantInvitation $invitation, string $token): void
    {
        $tenant = app(CurrentTenant::class)->tenant();

        try {
            Notification::route('mail', $invitation->email)->notify(new TeamInvitationNotification(
                token: $token,
                tenantName: $tenant->name,
                inviterName: (string) (auth()->user()?->name ?? $tenant->name),
                role: $invitation->role,
                expiresAt: $invitation->expires_at,
            ));
        } catch (Throwable $exception) {
            report($exception);

            throw new BusinessRuleException(
                "L'invitation est enregistrée, mais l'email n'a pas pu être envoyé. Utilisez « Renvoyer » dans quelques instants.",
                'invitation_mail_failed',
            );
        }
    }

    private function expiry(): \Illuminate\Support\Carbon
    {
        return now()->addDays((int) config('tenants.invitation_days', 7));
    }

    private function throttleKey(): string
    {
        return 'team-invitations|'.app(CurrentTenant::class)->id();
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