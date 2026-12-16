"use client";

import { useState } from "react";
import { toast } from "sonner";
import type { CredentialsView } from "@/components/team/credentials-dialog";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { Field } from "@/components/ui/field";
import { Select } from "@/components/ui/select";
import { useTeamMutations } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import type { AssignableRole, TeamMember, TeamRole } from "@/lib/api/team";

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

type BaseProps = { member: TeamMember; onClose: () => void };

export function RoleDialog({ member, roles, onClose }: BaseProps & { roles: AssignableRole[] }) {
  const mutations = useTeamMutations();
  const options = roles.filter((role) => role.value !== member.role);

  const [role, setRole] = useState<TeamRole | "">(options[0]?.value ?? "");
  const [fieldError, setFieldError] = useState<string | undefined>();
  const [error, setError] = useState<string | null>(null);

  async function confirm() {
    if (role === "") return;

    setFieldError(undefined);
    setError(null);

    try {
      const updated = await mutations.changeRole.mutateAsync({ id: member.id, role });

      toast.success(`${member.user.name} est maintenant ${updated.role_label.toLowerCase()}.`);
      onClose();
    } catch (caught) {
      if (caught instanceof ApiError && caught.code === "validation_error" && caught.fieldErrors.role?.[0]) {
        setFieldError(caught.fieldErrors.role[0]);
      } else {
        setError(errorMessage(caught));
      }
    }
  }

  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => {
        if (!open && !mutations.changeRole.isPending) onClose();
      }}
      title="Changer le rôle"
      description={`Le rôle de ${member.user.name} (aujourd'hui : ${member.role_label.toLowerCase()}) change tout de suite : ses accès sont mis à jour à sa prochaine action.`}
      confirmLabel="Changer le rôle"
      pending={mutations.changeRole.isPending}
      onConfirm={() => void confirm()}
      error={error}
    >
      <Field label="Nouveau rôle" error={fieldError}>
        <Select
          size="lg"
          options={options.map((item) => ({ value: item.value, label: item.label }))}
          value={role}
          onValueChange={(value) => {
            setRole(value as TeamRole);
            setFieldError(undefined);
          }}
          placeholder="Choisir un rôle"
        />
      </Field>
    </ConfirmDialog>
  );
}

export function SuspendDialog({ member, onClose }: BaseProps) {
  const mutations = useTeamMutations();
  const [error, setError] = useState<string | null>(null);

  async function confirm() {
    setError(null);

    try {
      await mutations.suspend.mutateAsync(member.id);
      toast.success(`L'accès de ${member.user.name} est suspendu.`);
      onClose();
    } catch (caught) {
      setError(errorMessage(caught));
    }
  }

  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => {
        if (!open && !mutations.suspend.isPending) onClose();
      }}
      title="Suspendre cet accès ?"
      description={`${member.user.name} ne pourra plus utiliser l'entreprise tout de suite. Son compte et tout ce qu'elle a enregistré sont conservés : vous pourrez réactiver son accès quand vous voulez.`}
      confirmLabel="Suspendre l'accès"
      destructive
      pending={mutations.suspend.isPending}
      onConfirm={() => void confirm()}
      error={error}
    />
  );
}

export function RemoveDialog({ member, onClose }: BaseProps) {
  const mutations = useTeamMutations();
  const [error, setError] = useState<string | null>(null);

  async function confirm() {
    setError(null);

    try {
      await mutations.remove.mutateAsync(member.id);
      toast.success(`${member.user.name} a été retiré de l'équipe.`);
      onClose();
    } catch (caught) {
      setError(errorMessage(caught));
    }
  }

  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => {
        if (!open && !mutations.remove.isPending) onClose();
      }}
      title="Retirer de l'équipe ?"
      description={`${member.user.name} perd l'accès à l'entreprise. Son compte n'est pas supprimé et les documents qu'elle a enregistrés gardent son nom. Pour lui redonner l'accès, il faudra la réinviter. Si vous voulez seulement couper l'accès un moment, suspendez-le plutôt.`}
      confirmLabel="Retirer de l'équipe"
      destructive
      pending={mutations.remove.isPending}
      onConfirm={() => void confirm()}
      error={error}
    />
  );
}

export function ResetPasswordDialog({
  member,
  onClose,
  onDone,
}: BaseProps & { onDone: (view: CredentialsView) => void }) {
  const mutations = useTeamMutations();
  const [error, setError] = useState<string | null>(null);

  async function confirm() {
    setError(null);

    try {
      const result = await mutations.resetPassword.mutateAsync(member.id);

      onDone({ name: member.user.name, credentials: result.credentials, kind: "reset" });
    } catch (caught) {
      setError(errorMessage(caught));
    }
  }

  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => {
        if (!open && !mutations.resetPassword.isPending) onClose();
      }}
      title="Réinitialiser le mot de passe ?"
      description={`Un nouveau mot de passe provisoire est créé pour ${member.user.name}, et ses connexions ouvertes sont fermées. L'ancien mot de passe ne fonctionne plus. Elle devra en choisir un nouveau dès sa prochaine connexion.`}
      confirmLabel="Réinitialiser"
      destructive
      pending={mutations.resetPassword.isPending}
      onConfirm={() => void confirm()}
      error={error}
    />
  );
}