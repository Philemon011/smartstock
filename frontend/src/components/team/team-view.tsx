"use client";

import { Mail, UserPlus, Users } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { PageHeader } from "@/components/app/page-header";
import { useActiveMembership } from "@/components/session/session-provider";
import { AddMemberSheet, type AddMode } from "@/components/team/add-member-sheet";
import { CredentialsDialog, type CredentialsView } from "@/components/team/credentials-dialog";
import { EventsPanel } from "@/components/team/events-panel";
import { InvitationsPanel } from "@/components/team/invitations-panel";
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
import { SegmentedControl } from "@/components/ui/segmented-control";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { useInvitations, useTeam, useTeamMutations } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import type { TeamMember } from "@/lib/api/team";
import { formatDateTime } from "@/lib/format";
import { pluralize } from "@/lib/session";

type Tab = "members" | "invitations" | "history";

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
  const invitations = useInvitations(allowed);
  const mutations = useTeamMutations();

  const [tab, setTab] = useState<Tab>("members");
  const [dialog, setDialog] = useState<Dialog | null>(null);
  const [credentials, setCredentials] = useState<CredentialsView | null>(null);
  const [add, setAdd] = useState<{ open: boolean; mode: AddMode }>({ open: false, mode: "email" });

  if (!allowed) {
    return (
      <Alert variant="danger" title="Accès réservé">
        Seuls le propriétaire et les administrateurs peuvent gérer l&apos;équipe.
      </Alert>
    );
  }

  const members = query.data?.data ?? [];
  const roles = query.data?.meta.assignable_roles ?? [];
  const canInvite = query.data?.meta.can.invite ?? false;
  const pendingCount = invitations.data?.length ?? 0;
  const busy = mutations.reactivate.isPending;

  const tabs = [
    { value: "members", label: "Membres" },
    { value: "invitations", label: pendingCount > 0 ? `Invitations (${pendingCount})` : "Invitations" },
    { value: "history", label: "Historique" },
  ] as const;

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

  const addButton = canInvite ? (
    <Button onClick={() => setAdd({ open: true, mode: "email" })}>
      <UserPlus strokeWidth={1.5} aria-hidden />
      Ajouter un membre
    </Button>
  ) : null;

  return (
    <div className="max-w-5xl space-y-8">
      <PageHeader
        title="Équipe"
        description="Les personnes qui ont accès à votre entreprise, et ce que chacune peut faire."
        actions={addButton}
      />

      <div className="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
        <SegmentedControl label="Sections de l'équipe" options={tabs} value={tab} onChange={setTab} />
      </div>

      {tab === "members" ? (
        query.isPending ? (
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

            {canInvite && members.length === 1 ? (
              <div className="flex flex-col gap-3 rounded-xl border border-dashed bg-card p-5 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-sm text-muted-foreground">
                  Vous êtes seul pour l&apos;instant. Invitez vos collaborateurs : chacun a son propre rôle et ses
                  propres accès.
                </p>
                <div className="flex shrink-0 flex-wrap gap-2">
                  <Button variant="secondary" size="sm" onClick={() => setAdd({ open: true, mode: "email" })}>
                    <Mail strokeWidth={1.5} aria-hidden />
                    Inviter par email
                  </Button>
                  <Button variant="secondary" size="sm" onClick={() => setAdd({ open: true, mode: "account" })}>
                    <UserPlus strokeWidth={1.5} aria-hidden />
                    Créer un compte
                  </Button>
                </div>
              </div>
            ) : null}
          </div>
        )
      ) : null}

      {tab === "invitations" ? (
        <InvitationsPanel canInvite={canInvite} onInvite={() => setAdd({ open: true, mode: "email" })} />
      ) : null}

      {tab === "history" ? <EventsPanel /> : null}

      <AddMemberSheet
        open={add.open}
        onOpenChange={(open) => setAdd((current) => ({ ...current, open }))}
        roles={roles}
        initialMode={add.mode}
        onInvited={() => setTab("invitations")}
        onCreated={(view) => {
          setTab("members");
          setCredentials(view);
        }}
      />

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