"use client";

import { ShieldCheck } from "lucide-react";
import { PasswordChangeForm } from "@/components/account/password-change-form";
import { BrandLogo } from "@/components/brand/brand-logo";
import { useSession } from "@/components/session/session-provider";
import { Button } from "@/components/ui/button";
import { firstName } from "@/lib/session";

/**
 * Affiché à la place de l'application tant qu'un compte créé par l'entreprise garde son mot de passe provisoire.
 * Il n'utilise pas l'entreprise active : la personne n'a encore rien à voir de l'application.
 */
export function ForcedPasswordChange() {
  const { session, signOut } = useSession();

  const name = session.status === "authenticated" ? firstName(session.me.user.name) : "";

  return (
    <div className="flex min-h-dvh flex-col bg-background px-6 py-8">
      <header>
        <BrandLogo />
      </header>

      <main className="flex flex-1 items-center py-10">
        <div className="mx-auto w-full max-w-[26rem] space-y-8">
          <div className="space-y-4">
            <span className="flex size-12 items-center justify-center rounded-full bg-primary/10 text-primary">
              <ShieldCheck className="size-6" strokeWidth={1.5} aria-hidden />
            </span>

            <div className="space-y-2">
              <h1 className="text-3xl">{name ? `Bienvenue ${name}` : "Bienvenue"}</h1>
              <p className="text-muted-foreground">
                Votre mot de passe actuel est provisoire. Choisissez le vôtre pour protéger votre compte : vous serez
                la seule personne à le connaître.
              </p>
            </div>
          </div>

          <PasswordChangeForm mode="forced" />

          <div className="border-t pt-5 text-center">
            <Button variant="ghost" size="sm" onClick={() => void signOut()}>
              Se déconnecter
            </Button>
          </div>
        </div>
      </main>
    </div>
  );
}