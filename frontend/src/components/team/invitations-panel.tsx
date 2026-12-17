"use client";

import { Mail, RefreshCw } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import { useInvitations, useTeamMutations } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import type { TeamInvitation } from "@/lib/api/team";
import { formatDate, formatDateTime } from "@/lib/format";

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

function ExpiryLabel({ invitation }: { invitation: TeamInvitation }) {
  const date = formatDate(invitation.expires_at.slice(0, 10));

  return invitation.status === "expired" ? (
    <Badge variant="danger">Expirée le {date}</Badge>
  ) : (
    <span className="text-xs text-muted-foreground">Expire le {date}</span>
  );
}

type InvitationsPanelProps = {
  canInvite: boolean;
  onInvite: () => void;
};

export function InvitationsPanel({ canInvite, onInvite }: InvitationsPanelProps) {
  const query = useInvitations();
  const mutations = useTeamMutations();

  const [toRevoke, setToRevoke] = useState<TeamInvitation | null>(null);
  const [revokeError, setRevokeError] = useState<string | null>(null);

  const invitations = query.data ?? [];
  const resendingId = mutations.resendInvitation.isPending ? mutations.resendInvitation.variables : null;

  async function resend(invitation: TeamInvitation) {
    try {
      await mutations.resendInvitation.mutateAsync(invitation.id);
      toast.success(`Invitation renvoyée à ${invitation.email} : l'ancien lien ne fonctionne plus.`);
    } catch (error) {
      toast.error(errorMessage(error));
    }
  }

  async function confirmRevoke() {
    if (!toRevoke) return;

    setRevokeError(null);

    try {
      await mutations.revokeInvitation.mutateAsync(toRevoke.id);
      toast.success(`L'invitation de ${toRevoke.email} est annulée.`);
      setToRevoke(null);
    } catch (error) {
      setRevokeError(errorMessage(error));
    }
  }

  if (query.isPending) {
    return (
      <div className="space-y-3">
        {Array.from({ length: 3 }).map((_, index) => (
          <Skeleton key={index} className="h-20 w-full rounded-xl" />
        ))}
      </div>
    );
  }

  if (query.isError && !query.data) {
    return (
      <div className="space-y-4">
        <Alert variant="danger" title="Impossible de charger les invitations">
          {errorMessage(query.error)}
        </Alert>
        <Button variant="secondary" onClick={() => void query.refetch()}>
          Réessayer
        </Button>
      </div>
    );
  }

  if (invitations.length === 0) {
    return (
      <EmptyState
        icon={Mail}
        title="Aucune invitation en attente"
        description="Invitez quelqu'un par email : son invitation apparaît ici jusqu'à ce qu'elle soit acceptée."
        action={
          canInvite ? (
            <Button onClick={onInvite}>
              <Mail strokeWidth={1.5} aria-hidden />
              Inviter par email
            </Button>
          ) : undefined
        }
      />
    );
  }

  return (
    <>
      <ul className="space-y-3">
        {invitations.map((invitation) => (
          <li key={invitation.id} className="rounded-xl border bg-card p-4 shadow-card sm:p-5">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
              <div className="min-w-0 space-y-1.5">
                <p className="break-all font-medium text-foreground">{invitation.email}</p>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                  <Badge>{invitation.role_label}</Badge>
                  <ExpiryLabel invitation={invitation} />
                </div>
                <p className="text-xs text-muted-foreground">
                  {invitation.invited_by ? `Invité par ${invitation.invited_by}` : "Invitation"}
                  {invitation.last_sent_at ? ` · envoyée le ${formatDateTime(invitation.last_sent_at)}` : ""}
                  {invitation.send_count > 1 ? ` (${invitation.send_count} fois)` : ""}
                </p>
              </div>

              <div className="flex shrink-0 gap-2">
                {invitation.can.resend ? (
                  <Button
                    variant="secondary"
                    size="sm"
                    loading={resendingId === invitation.id}
                    onClick={() => void resend(invitation)}
                  >
                    <RefreshCw strokeWidth={1.5} aria-hidden />
                    Renvoyer
                  </Button>
                ) : null}

                {invitation.can.revoke ? (
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => {
                      setRevokeError(null);
                      setToRevoke(invitation);
                    }}
                  >
                    Annuler
                  </Button>
                ) : null}
              </div>
            </div>
          </li>
        ))}
      </ul>

      <ConfirmDialog
        open={toRevoke !== null}
        onOpenChange={(open) => {
          if (!open && !mutations.revokeInvitation.isPending) setToRevoke(null);
        }}
        title="Annuler cette invitation ?"
        description={
          toRevoke
            ? `Le lien envoyé à ${toRevoke.email} ne fonctionnera plus. Vous pourrez inviter cette personne de nouveau plus tard.`
            : ""
        }
        confirmLabel="Annuler l'invitation"
        destructive
        pending={mutations.revokeInvitation.isPending}
        onConfirm={() => void confirmRevoke()}
        error={revokeError}
      />
    </>
  );
}