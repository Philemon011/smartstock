"use client";

import { Loader2, MailCheck } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { PasswordInput } from "@/components/ui/password-input";
import { setPreferredTenantId } from "@/lib/active-tenant";
import { fetchMe, logout, type Me } from "@/lib/api/auth";
import { ApiError } from "@/lib/api/client";
import { acceptInvitation, getInvitation, type InvitationPreview } from "@/lib/api/invitations";
import type { TeamRole } from "@/lib/api/team";
import { formatDate } from "@/lib/format";
import { pickFieldMessages } from "@/lib/forms";

const ROLE_ABOUT: Record<TeamRole, string> = {
  owner: "Vous aurez tous les droits, y compris la gestion de l'équipe.",
  admin: "Vous gérerez l'équipe, les paramètres et toutes les opérations de l'entreprise.",
  stock_manager: "Vous gérerez le catalogue, les entrées, les sorties, les transferts et les inventaires.",
  seller: "Vous enregistrerez les ventes et les encaissements, et gérerez les clients.",
  viewer: "Vous pourrez consulter les informations de l'entreprise, sans rien modifier.",
};

type View =
  | { kind: "loading" }
  | { kind: "invalid" }
  | { kind: "failed"; message: string }
  | { kind: "unusable"; invitation: InvitationPreview }
  | { kind: "ready"; invitation: InvitationPreview; me: Me | null };

const FIELDS = ["name", "password"] as const;
type FieldName = (typeof FIELDS)[number];
type FieldMessages = Partial<Record<FieldName, string>>;

/** Ces réponses du serveur signifient que le lien ne peut plus servir. */
const DEAD_LINK_CODES = [
  "invitation_used",
  "invitation_revoked",
  "invitation_expired",
  "invitation_invalid",
  "invitation_not_found",
];

function Centered({ children }: { children: React.ReactNode }) {
  return <div className="space-y-6">{children}</div>;
}

function Header({ title, subtitle }: { title: string; subtitle?: string }) {
  return (
    <header className="space-y-2">
      <h1 className="text-3xl">{title}</h1>
      {subtitle ? <p className="text-muted-foreground">{subtitle}</p> : null}
    </header>
  );
}

function Summary({ invitation }: { invitation: InvitationPreview }) {
  return (
    <section className="rounded-xl border bg-background p-5">
      <p className="text-sm text-muted-foreground">Vous êtes invité(e) à rejoindre</p>
      <p className="mt-1 break-words font-display text-2xl font-semibold tracking-heading text-foreground">
        {invitation.tenant_name}
      </p>

      <div className="mt-4 flex flex-wrap items-center gap-2">
        <Badge>{invitation.role_label}</Badge>
        {invitation.inviter_name ? (
          <span className="text-sm text-muted-foreground">Invitation de {invitation.inviter_name}</span>
        ) : null}
      </div>

      {invitation.role ? <p className="mt-3 text-sm text-muted-foreground">{ROLE_ABOUT[invitation.role]}</p> : null}

      {invitation.expires_at ? (
        <p className="mt-3 text-xs text-subtle-foreground">
          Valable jusqu&apos;au {formatDate(invitation.expires_at.slice(0, 10))}
        </p>
      ) : null}
    </section>
  );
}

const UNUSABLE_TEXT = {
  accepted: {
    title: "Invitation déjà utilisée",
    message: "Ce lien a déjà servi. Si c'était vous, connectez-vous pour accéder à l'entreprise.",
  },
  revoked: {
    title: "Invitation annulée",
    message: "Cette invitation a été annulée. Demandez-en une nouvelle à la personne qui vous a invité.",
  },
  expired: {
    title: "Invitation expirée",
    message: "Cette invitation a expiré. Demandez-en une nouvelle à la personne qui vous a invité.",
  },
} as const;

export function InvitationAccept({ token }: { token: string }) {
  const router = useRouter();

  const [view, setView] = useState<View>({ kind: "loading" });
  const [name, setName] = useState("");
  const [password, setPassword] = useState("");
  const [fieldMessages, setFieldMessages] = useState<FieldMessages>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [signingOut, setSigningOut] = useState(false);

  const formRef = useRef<HTMLFormElement>(null);

  const load = useCallback(
    async (signal?: AbortSignal) => {
      try {
        const [invitation, me] = await Promise.all([
          getInvitation(token, signal),
          fetchMe(signal).catch(() => null),
        ]);

        if (signal?.aborted) return;

        setView(
          invitation.status === "valid"
            ? { kind: "ready", invitation, me }
            : { kind: "unusable", invitation },
        );
      } catch (error) {
        if (signal?.aborted) return;

        if (error instanceof ApiError && error.code === "invitation_not_found") {
          setView({ kind: "invalid" });
          return;
        }

        setView({
          kind: "failed",
          message: error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.",
        });
      }
    },
    [token],
  );

  useEffect(() => {
    const controller = new AbortController();

    void load(controller.signal);

    return () => controller.abort();
  }, [load]);

  function enter(tenantId: string) {
    setPreferredTenantId(tenantId);
    router.replace("/");
  }

  async function join() {
    if (submitting) return;

    setSubmitting(true);
    setFormError(null);

    try {
      const result = await acceptInvitation(token, null);

      enter(result.tenant_id);
    } catch (error) {
      handleFailure(error);
      setSubmitting(false);
    }
  }

  async function createAccount(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (submitting) return;

    setSubmitting(true);
    setFormError(null);
    setFieldMessages({});

    try {
      const result = await acceptInvitation(token, { name, password });

      enter(result.tenant_id);
    } catch (error) {
      if (error instanceof ApiError && error.code === "validation_error") {
        const messages = pickFieldMessages(error.fieldErrors, FIELDS);

        if (Object.keys(messages).length > 0) {
          setFieldMessages(messages);
          setSubmitting(false);
          window.setTimeout(() => {
            formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
          }, 0);
          return;
        }
      }

      handleFailure(error);
      setSubmitting(false);
    }
  }

  function handleFailure(error: unknown) {
    if (error instanceof ApiError && error.code === "account_exists") {
      // Un compte a été créé entre-temps pour cette adresse : la page passe en mode « connexion ».
      void load();
      return;
    }

    if (error instanceof ApiError && DEAD_LINK_CODES.includes(error.code)) {
      void load();
      setFormError(error.message);
      return;
    }

    setFormError(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
  }

  async function switchAccount() {
    setSigningOut(true);

    try {
      await logout();
    } catch {
      // Même si la déconnexion échoue, on recharge l'état réel de la session.
    }

    setSigningOut(false);
    setView({ kind: "loading" });
    await load();
  }

  if (view.kind === "loading") {
    return (
      <div role="status" className="flex justify-center py-16">
        <Loader2 className="size-6 animate-spin text-muted-foreground" strokeWidth={1.5} aria-hidden />
        <span className="sr-only">Vérification de votre invitation…</span>
      </div>
    );
  }

  if (view.kind === "invalid") {
    return (
      <Centered>
        <Header title="Lien invalide" />
        <Alert variant="danger" title="Ce lien d'invitation n'est pas valide">
          Vérifiez que vous avez copié le lien en entier, ou demandez une nouvelle invitation à la personne qui
          vous l&apos;a envoyée.
        </Alert>
        <Link href="/login" className={buttonVariants({ variant: "secondary", size: "lg", className: "w-full" })}>
          Aller à la connexion
        </Link>
      </Centered>
    );
  }

  if (view.kind === "failed") {
    return (
      <Centered>
        <Header title="Invitation" />
        <Alert variant="danger" title="Impossible de vérifier votre invitation">
          {view.message}
        </Alert>
        <Button
          size="lg"
          className="w-full"
          onClick={() => {
            setView({ kind: "loading" });
            void load();
          }}
        >
          Réessayer
        </Button>
      </Centered>
    );
  }

  if (view.kind === "unusable") {
    const text = UNUSABLE_TEXT[view.invitation.status as keyof typeof UNUSABLE_TEXT] ?? UNUSABLE_TEXT.expired;

    return (
      <Centered>
        <Header
          title={text.title}
          subtitle={view.invitation.tenant_name ? `Entreprise : ${view.invitation.tenant_name}` : undefined}
        />
        <Alert variant="warning" title={text.title}>
          {formError ?? text.message}
        </Alert>
        <Link href="/login" className={buttonVariants({ size: "lg", className: "w-full" })}>
          Aller à la connexion
        </Link>
      </Centered>
    );
  }

  const { invitation, me } = view;
  const next = `/login?next=${encodeURIComponent(`/invitations/${token}`)}`;
  const sameAccount = me !== null && me.user.email.toLowerCase() === (invitation.email ?? "").toLowerCase();

  // Connecté avec la bonne adresse : un clic suffit.
  if (me && sameAccount) {
    return (
      <Centered>
        <Header title="Rejoindre l'équipe" subtitle={`Connecté en tant que ${me.user.name}.`} />
        <Summary invitation={invitation} />

        {formError ? <Alert variant="danger" title="Impossible de rejoindre l'entreprise">{formError}</Alert> : null}

        <Button size="lg" className="w-full" loading={submitting} onClick={() => void join()}>
          Rejoindre {invitation.tenant_name}
        </Button>
      </Centered>
    );
  }

  // Connecté avec une autre adresse : on l'explique avant toute action.
  if (me) {
    return (
      <Centered>
        <Header title="Un autre compte est connecté" />
        <Summary invitation={invitation} />

        <Alert variant="warning" title="Cette invitation est pour une autre adresse">
          Elle est destinée à <strong>{invitation.email}</strong>, mais vous êtes connecté avec{" "}
          <strong>{me.user.email}</strong>. Déconnectez-vous pour continuer avec la bonne adresse.
        </Alert>

        <Button size="lg" className="w-full" loading={signingOut} onClick={() => void switchAccount()}>
          Se déconnecter et continuer
        </Button>
      </Centered>
    );
  }

  // La personne a déjà un compte : elle doit d'abord se connecter.
  if (invitation.account_exists) {
    return (
      <Centered>
        <Header title="Rejoindre l'équipe" subtitle="Un compte existe déjà pour cette adresse." />
        <Summary invitation={invitation} />

        <p className="text-sm text-muted-foreground">
          Connectez-vous avec <strong className="text-foreground">{invitation.email}</strong> : vous reviendrez ici
          pour accepter l&apos;invitation.
        </p>

        <Link href={next} className={buttonVariants({ size: "lg", className: "w-full" })}>
          Se connecter pour accepter
        </Link>
      </Centered>
    );
  }

  // Nouvelle personne : elle crée son compte, l'adresse est déjà confirmée par le lien.
  return (
    <Centered>
      <Header title="Créez votre compte" subtitle="Quelques secondes suffisent pour rejoindre l'équipe." />
      <Summary invitation={invitation} />

      <form
        ref={formRef}
        noValidate
        onSubmit={createAccount}
        aria-busy={submitting || undefined}
        className="space-y-5"
      >
        <div className="flex items-start gap-3 rounded-lg bg-success-soft p-3 text-sm text-success">
          <MailCheck className="mt-0.5 size-4 shrink-0" strokeWidth={1.5} aria-hidden />
          <p>
            Votre adresse <strong>{invitation.email}</strong> est déjà confirmée : vous n&apos;aurez rien à vérifier.
          </p>
        </div>

        <Field label="Nom complet" error={fieldMessages.name}>
          <Input
            size="lg"
            name="name"
            autoComplete="name"
            placeholder="Awa Sow"
            value={name}
            onChange={(event) => {
              setName(event.target.value);
              setFieldMessages((previous) => ({ ...previous, name: undefined }));
            }}
          />
        </Field>

        <Field
          label="Mot de passe"
          error={fieldMessages.password}
          hint="Les mots de passe déjà apparus dans des fuites de données sont refusés."
        >
          <PasswordInput
            size="lg"
            name="password"
            autoComplete="new-password"
            placeholder="Choisissez un mot de passe"
            value={password}
            onChange={(event) => {
              setPassword(event.target.value);
              setFieldMessages((previous) => ({ ...previous, password: undefined }));
            }}
          />
        </Field>

        {formError ? (
          <Alert variant="danger" title="Impossible de créer votre compte">
            {formError}
          </Alert>
        ) : null}

        <Button type="submit" size="lg" className="w-full" loading={submitting}>
          Créer mon compte et rejoindre
        </Button>
      </form>

      <p className="text-center text-sm text-muted-foreground">
        Vous avez déjà un compte avec une autre adresse ?{" "}
        <Link href="/login" className="font-medium text-primary underline-offset-4 hover:underline">
          Se connecter
        </Link>
      </p>
    </Centered>
  );
}