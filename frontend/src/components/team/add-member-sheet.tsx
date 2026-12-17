"use client";

import { useRef, useState, type FormEvent } from "react";
import { toast } from "sonner";
import type { CredentialsView } from "@/components/team/credentials-dialog";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { Select } from "@/components/ui/select";
import { Sheet, SheetContent } from "@/components/ui/sheet";
import { useTeamMutations } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import type { AssignableRole, TeamRole } from "@/lib/api/team";
import { pickFieldMessages } from "@/lib/forms";

export type AddMode = "email" | "account";

const MODES = [
  { value: "email", label: "Par email" },
  { value: "account", label: "Sans email" },
] as const;

const FIELDS = ["email", "name", "role"] as const;

type FieldName = (typeof FIELDS)[number];
type FieldMessages = Partial<Record<FieldName, string>>;

const ROLE_HELP: Record<TeamRole, string> = {
  owner: "Tous les droits, y compris la gestion de l'équipe. Peut nommer d'autres propriétaires.",
  admin: "Gère l'équipe, les paramètres et toutes les opérations. Ne peut pas gérer les propriétaires ni les autres administrateurs.",
  stock_manager:
    "Gère le catalogue, les entrées, sorties, transferts et inventaires, et voit les coûts. Ne vend pas.",
  seller:
    "Enregistre les ventes et les encaissements, gère les clients et fait des transferts. Ne voit jamais les prix d'achat ni les marges.",
  viewer: "Consulte les informations sans rien modifier.",
};

type AddMemberSheetProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  roles: AssignableRole[];
  initialMode: AddMode;
  onInvited: () => void;
  onCreated: (view: CredentialsView) => void;
};

function AddMemberForm({
  roles,
  initialMode,
  onClose,
  onInvited,
  onCreated,
}: Omit<AddMemberSheetProps, "open" | "onOpenChange"> & { onClose: () => void }) {
  const mutations = useTeamMutations();
  const formRef = useRef<HTMLFormElement>(null);

  const [mode, setMode] = useState<AddMode>(initialMode);
  const [email, setEmail] = useState("");
  const [name, setName] = useState("");
  const [role, setRole] = useState<string>(
    roles.find((item) => item.value === "seller")?.value ?? roles[0]?.value ?? "",
  );
  const [messages, setMessages] = useState<FieldMessages>({});
  const [formError, setFormError] = useState<string | null>(null);

  const pending = mutations.invite.isPending || mutations.createAccount.isPending;

  function clear(field: FieldName) {
    setMessages((previous) => ({ ...previous, [field]: undefined }));
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (pending) return;

    setFormError(null);
    setMessages({});

    try {
      if (mode === "email") {
        const invitation = await mutations.invite.mutateAsync({ email: email.trim(), role: role as TeamRole });

        toast.success(`Invitation envoyée à ${invitation.email}.`);
        onInvited();
      } else {
        const result = await mutations.createAccount.mutateAsync({ name, role: role as TeamRole });

        onCreated({ name: result.member.user.name, credentials: result.credentials, kind: "created" });
      }

      onClose();
    } catch (error) {
      if (error instanceof ApiError && error.code === "invitation_mail_failed") {
        // L'invitation est enregistrée : seul l'email n'est pas parti.
        toast.error(error.message);
        onInvited();
        onClose();
        return;
      }

      if (error instanceof ApiError && error.code === "validation_error") {
        const fieldMessages = pickFieldMessages(error.fieldErrors, FIELDS);

        if (Object.keys(fieldMessages).length > 0) {
          setMessages(fieldMessages);
          window.setTimeout(() => {
            formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
          }, 0);
          return;
        }
      }

      setFormError(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
    }
  }

  return (
    <form
      ref={formRef}
      noValidate
      onSubmit={handleSubmit}
      aria-busy={pending || undefined}
      className="flex min-h-0 flex-1 flex-col"
    >
      <div className="flex-1 space-y-5 overflow-y-auto px-6 py-6">
        <SegmentedControl
          label="Comment ajouter cette personne"
          options={MODES}
          value={mode}
          onChange={(value) => {
            setMode(value);
            setMessages({});
            setFormError(null);
          }}
        />

        <p className="text-sm text-muted-foreground">
          {mode === "email"
            ? "La personne reçoit un email avec un lien valable 7 jours. Elle y crée son compte, ou rejoint l'entreprise si elle en a déjà un."
            : "Pour quelqu'un qui n'a pas d'adresse email. Un identifiant de connexion et un mot de passe provisoire sont créés : ils ne s'affichent qu'une seule fois, à remettre à la personne."}
        </p>

        {mode === "email" ? (
          <Field label="Adresse email" error={messages.email}>
            <Input
              size="lg"
              type="email"
              name="email"
              inputMode="email"
              autoComplete="off"
              placeholder="collaborateur@exemple.com"
              value={email}
              onChange={(event) => {
                setEmail(event.target.value);
                clear("email");
              }}
            />
          </Field>
        ) : (
          <Field label="Nom complet" error={messages.name}>
            <Input
              size="lg"
              name="name"
              autoComplete="off"
              placeholder="Awa Sow"
              value={name}
              onChange={(event) => {
                setName(event.target.value);
                clear("name");
              }}
            />
          </Field>
        )}

        <Field
          label="Rôle"
          error={messages.role}
          hint={role !== "" ? ROLE_HELP[role as TeamRole] : undefined}
        >
          <Select
            size="lg"
            options={roles.map((item) => ({ value: item.value, label: item.label }))}
            value={role}
            onValueChange={(value) => {
              setRole(value);
              clear("role");
            }}
            placeholder="Choisir un rôle"
          />
        </Field>

        {formError ? (
          <Alert variant="danger" title="Ajout impossible">
            {formError}
          </Alert>
        ) : null}
      </div>

      <div className="flex gap-3 border-t px-6 py-4">
        <Button type="button" variant="secondary" size="lg" className="flex-1" onClick={onClose}>
          Annuler
        </Button>
        <Button type="submit" size="lg" className="flex-1" loading={pending}>
          {mode === "email" ? "Envoyer l'invitation" : "Créer le compte"}
        </Button>
      </div>
    </form>
  );
}

export function AddMemberSheet({ open, onOpenChange, ...props }: AddMemberSheetProps) {
  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent title="Ajouter un membre" description="Donnez accès à votre entreprise à une nouvelle personne.">
        <AddMemberForm {...props} onClose={() => onOpenChange(false)} />
      </SheetContent>
    </Sheet>
  );
}