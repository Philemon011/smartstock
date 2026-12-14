<?php

namespace App\Notifications;

use App\Enums\TenantRole;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamInvitationNotification extends Notification
{
    public function __construct(
        public readonly string $token,
        public readonly string $tenantName,
        public readonly string $inviterName,
        public readonly TenantRole $role,
        public readonly CarbonInterface $expiresAt,
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('app.frontend_url'), '/')."/invitations/{$this->token}";
        $app = (string) config('app.name');

        return (new MailMessage)
            ->subject("Invitation à rejoindre {$this->tenantName}")
            ->greeting('Bonjour,')
            ->line("{$this->inviterName} vous invite à rejoindre l'espace « {$this->tenantName} » sur {$app}, avec le rôle {$this->role->label()}.")
            ->action("Accepter l'invitation", $url)
            ->line("Ce lien est valable jusqu'au ".$this->expiresAt->copy()->locale('fr')->isoFormat('D MMMM YYYY').'.')
            ->line("Si vous ne connaissez pas cette entreprise, ignorez ce message : rien ne sera créé.")
            ->salutation("L'équipe {$app}");
    }
}