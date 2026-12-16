"use client";

import { Users } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { PageHeader } from "@/components/app/page-header";
import { useActiveMembership } from "@/components/session/session-provider";
import { CredentialsDialog, type CredentialsView } from "@/components/team/credentials-dialog";
import {
  RemoveDialog,
  ResetPasswordDialog,
  RoleDialog,
  SuspendDialog,
} from "@/components/team/member-dialogs";
import { MemberActions, type MemberHandlers } from "@/components/team/member-actions";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { useTeam, useTeamMutations } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import type { TeamMember } from "@/lib/api/team";
import { formatDateTime } from "@/lib/format";
import { pluralize } from "@/lib/session";

type Dialog =
  | { type: "role"; member: TeamMember }
  | { type: "suspend"; member: TeamMember }
  | { type: "remove"; member: TeamMember }
  | { type: "reset"; member: TeamMember };

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

function ListSkeleton() {
  return (
    <div className="space-y-3">
      {Array.from({ length: 4 }).map((_, index) => (
        <Skeleton key={index} className="h-16 w-full rounded-xl" />
      ))}
    </div>
  );
}

function StatusBadge({ member }: { member: TeamMember }) {
  return member.status === "active" ? (
    <Badge variant="success">{member.status_label}</Badge>
  ) : (
    <Badge variant="warning">{member.status_label}</Badge>
  );
}

function MemberIdentity({ member }: { member: TeamMember }) {
  return (
    <div className="min-w-0 space-y-1">
      <p className="flex flex-wrap items-center gap-2 font-medium text-foreground">
        <span className="break-words">{member.user.name}</span>
        {member.is_self ? <Badge>Vous</Badge> : null}
      </p>
      <p className="break-all text-xs text-muted-foreground">{member.user.email}</p>
      {member.account_type === "managed" ? (
        <p className="text-xs text-muted-foreground">
          Compte sans email
          {member.must_change_password ? " · mot de passe provisoire pas encore changé" : ""}
        </p>
      ) : null}
    </div>
  );
}

function lastLogin(member: TeamMember): string {
  return member.user.last_login_at ? formatDateTime(member.user.last_login_at) : "Jamais connecté";
}

type ListProps = { members: TeamMember[]; busy: boolean; handlers: MemberHandlers };

function MemberTable({ members, busy, handlers }: ListProps) {
  return (
    <div className="hidden overflow-hidden rounded-xl border bg-card shadow-card md:block">
      <Table>
        <TableHeader>
          <TableRow className="hover:bg-transparent">
            <TableHead>Membre</TableHead>
            <TableHead>Rôle</TableHead>
            <TableHead className="hidden lg:table-cell">Dernière connexion</TableHead>
            <TableHead>Statut</TableHead>
            <TableHead className="w-16">
              <span className="sr-only">Actions</span>
            </TableHead>
          </TableRow>
        </TableHeader>

        <TableBody>
          {members.map((member) => (
            <TableRow key={member.id}>
              <TableCell>
                <MemberIdentity member={member} />
              </TableCell>

              <TableCell className="text-foreground">{member.role_label}</TableCell>

              <TableCell className="hidden text-muted-foreground lg:table-cell">{lastLogin(member)}</TableCell>

              <TableCell>
                <StatusBadge member={member} />
              </TableCell>

              <TableCell className="text-right">
                <MemberActions member={member} busy={busy} handlers={handlers} />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  );
}

function MemberCards({ members, busy, handlers }: ListProps) {
  return (
    <ul className="space-y-3 md:hidden">
      {members.map((member) => (
        <li key={member.id} className="rounded-xl border bg-card p-4 shadow-card">
          <div className="flex items-start justify-between gap-3">
            <MemberIdentity member={member} />
            <MemberActions member={member} busy={busy} handlers={handlers} />
          </div>

          <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2">
              <Badge>{member.role_label}</Badge>
              <StatusBadge member={member} />
            </div>
            <p className="text-xs text-muted-foreground">{lastLogin(member)}</p>
          </div>
        </li>
      ))}
    </ul>
  );
}

export function TeamView() {
  const { abilities } = useActiveMembership();
  const allowed = abilities.manage_team;

  const query = useTeam(allowed);
  const mutations = useTeamMutations();

  const [dialog, setDialog] = useState<Dialog | null>(null);
  const [credentials, setCredentials] = useState<CredentialsView | null>(null);

  if (!allowed) {
    return (
      <Alert variant="danger" title="Accès réservé">
        Seuls le propriétaire et les administrateurs peuvent gérer l&apos;équipe.
      </Alert>
    );
  }

  const members = query.data?.data ?? [];
  const roles = query.data?.meta.assignable_roles ?? [];
  const busy = mutations.reactivate.isPending;

  async function reactivate(member: TeamMember) {
    try {
      await mutations.reactivate.mutateAsync(member.id);
      toast.success(`L'accès de ${member.user.name} est réactivé.`);
    } catch (error) {
      toast.error(errorMessage(error));
    }
  }

  const handlers: MemberHandlers = {
    onChangeRole: (member) => setDialog({ type: "role", member }),
    onResetPassword: (member) => setDialog({ type: "reset", member }),
    onSuspend: (member) => setDialog({ type: "suspend", member }),
    onReactivate: (member) => void reactivate(member),
    onRemove: (member) => setDialog({ type: "remove", member }),
  };

  const close = () => setDialog(null);

  return (
    <div className="max-w-5xl space-y-8">
      <PageHeader
        title="Équipe"
        description="Les personnes qui ont accès à votre entreprise, et ce que chacune peut faire."
      />

      {query.isPending ? (
        <ListSkeleton />
      ) : query.isError && !query.data ? (
        <div className="space-y-4">
          <Alert variant="danger" title="Impossible de charger l'équipe">
            {errorMessage(query.error)}
          </Alert>
          <Button variant="secondary" onClick={() => void query.refetch()}>
            Réessayer
          </Button>
        </div>
      ) : members.length === 0 ? (
        <EmptyState icon={Users} title="Aucun membre" description="Votre équipe apparaîtra ici." />
      ) : (
        <div className="space-y-4">
          <p className="text-sm text-muted-foreground">{pluralize(members.length, "membre", "membres")}</p>
          <MemberTable members={members} busy={busy} handlers={handlers} />
          <MemberCards members={members} busy={busy} handlers={handlers} />
        </div>
      )}

      {dialog?.type === "role" ? (
        <RoleDialog key={dialog.member.id} member={dialog.member} roles={roles} onClose={close} />
      ) : null}
      {dialog?.type === "suspend" ? <SuspendDialog member={dialog.member} onClose={close} /> : null}
      {dialog?.type === "remove" ? <RemoveDialog member={dialog.member} onClose={close} /> : null}
      {dialog?.type === "reset" ? (
        <ResetPasswordDialog
          member={dialog.member}
          onClose={close}
          onDone={(view) => {
            close();
            setCredentials(view);
          }}
        />
      ) : null}

      <CredentialsDialog view={credentials} onClose={() => setCredentials(null)} />
    </div>
  );
}