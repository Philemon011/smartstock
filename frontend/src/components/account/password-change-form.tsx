"use client";

import { useRef, useState, type FormEvent } from "react";
import { toast } from "sonner";
import { useSession } from "@/components/session/session-provider";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { PasswordInput } from "@/components/ui/password-input";
import { changePassword } from "@/lib/api/auth";
import { ApiError } from "@/lib/api/client";
import { pickFieldMessages } from "@/lib/forms";

const FIELDS = ["current_password", "password"] as const;

type FieldName = (typeof FIELDS)[number] | "confirm";
type FieldMessages = Partial<Record<FieldName, string>>;

type PasswordChangeFormProps = {
  /** « forced » : première connexion avec un mot de passe provisoire. « voluntary » : changement choisi par la personne. */
  mode: "forced" | "voluntary";
};

export function PasswordChangeForm({ mode }: PasswordChangeFormProps) {
  const { refresh } = useSession();
  const forced = mode === "forced";
  const formRef = useRef<HTMLFormElement>(null);

  const [current, setCurrent] = useState("");
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [messages, setMessages] = useState<FieldMessages>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  function clear(field: FieldName) {
    setMessages((previous) => ({ ...previous, [field]: undefined }));
  }

  function focusFirstInvalid() {
    window.setTimeout(() => {
      formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
    }, 0);
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (submitting) return;

    setFormError(null);
    setMessages({});

    if (password !== confirm) {
      setMessages({ confirm: "Les deux mots de passe ne sont pas identiques." });
      focusFirstInvalid();
      return;
    }

    setSubmitting(true);

    try {
      await changePassword({ current_password: current, password });

      setCurrent("");
      setPassword("");
      setConfirm("");

      if (forced) {
        toast.success("Votre mot de passe est enregistré. Bienvenue !");
        // La session est rechargée : l'application s'ouvre à la place de cet écran.
        await refresh();
      } else {
        toast.success("Mot de passe modifié. Vos autres appareils ont été déconnectés.");
        setSubmitting(false);
      }
    } catch (error) {
      if (error instanceof ApiError && error.code === "validation_error") {
        const fieldMessages = pickFieldMessages(error.fieldErrors, FIELDS);

        if (Object.keys(fieldMessages).length > 0) {
          setMessages(fieldMessages);
          setSubmitting(false);
          focusFirstInvalid();
          return;
        }
      }

      setFormError(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
      setSubmitting(false);
    }
  }

  return (
    <form
      ref={formRef}
      noValidate
      onSubmit={handleSubmit}
      aria-busy={submitting || undefined}
      className="space-y-5"
    >
      <Field label={forced ? "Mot de passe provisoire" : "Mot de passe actuel"} error={messages.current_password}>
        <PasswordInput
          size="lg"
          name="current_password"
          autoComplete="current-password"
          placeholder={forced ? "Celui qui vous a été remis" : "Votre mot de passe actuel"}
          value={current}
          onChange={(event) => {
            setCurrent(event.target.value);
            clear("current_password");
          }}
        />
      </Field>

      <Field
        label="Nouveau mot de passe"
        error={messages.password}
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
            clear("password");
          }}
        />
      </Field>

      <Field label="Confirmer le nouveau mot de passe" error={messages.confirm}>
        <PasswordInput
          size="lg"
          name="confirm"
          autoComplete="new-password"
          placeholder="Saisissez-le une seconde fois"
          value={confirm}
          onChange={(event) => {
            setConfirm(event.target.value);
            clear("confirm");
          }}
        />
      </Field>

      {formError ? (
        <Alert variant="danger" title="Modification impossible">
          {formError}
        </Alert>
      ) : null}

      <Button type="submit" size="lg" className={forced ? "w-full" : undefined} loading={submitting}>
        {forced ? "Enregistrer et continuer" : "Changer le mot de passe"}
      </Button>
    </form>
  );
}