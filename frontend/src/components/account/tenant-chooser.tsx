"use client";

import { Building2, ChevronRight } from "lucide-react";
import { BrandLogo } from "@/components/brand/brand-logo";
import { useSession } from "@/components/session/session-provider";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useSwitchTenant } from "@/hooks/use-switch-tenant";
import { firstName } from "@/lib/session";

/** Affiché à la place de l'application tant qu'aucune entreprise n'est choisie sur cet appareil. */
export function TenantChooser() {
  const { session, signOut } = useSession();
  const switchTo = useSwitchTenant();

  if (session.status !== "authenticated") return null;

  const active = session.me.memberships.filter((membership) => membership.status === "active");

  return (
    <div className="flex min-h-dvh flex-col bg-background px-6 py-8">
      <header>
        <BrandLogo />
      </header>

      <main className="flex flex-1 items-center py-10">
        <div className="mx-auto w-full max-w-[28rem] space-y-8">
          <div className="space-y-2">
            <h1 className="text-3xl">Bonjour {firstName(session.me.user.name)}</h1>
            <p className="text-muted-foreground">
              Vous avez accès à plusieurs entreprises. Choisissez celle sur laquelle vous voulez travailler : vous
              pourrez en changer à tout moment depuis le menu de votre compte.
            </p>
          </div>

          <ul className="space-y-3">
            {active.map((membership) => (
              <li key={membership.tenant.id}>
                <button
                  type="button"
                  onClick={() => switchTo(membership, { goHome: false })}
                  className="flex w-full items-center gap-4 rounded-xl border bg-card p-4 text-left shadow-card outline-none transition-[background-color,box-shadow] duration-200 ease-smooth hover:bg-accent/40 focus-visible:ring-4 focus-visible:ring-ring/15"
                >
                  <span className="flex size-11 shrink-0 items-center justify-center rounded-md bg-accent text-muted-foreground">
                    <Building2 className="size-5" strokeWidth={1.5} aria-hidden />
                  </span>

                  <span className="min-w-0 flex-1">
                    <span className="block break-words font-medium text-foreground">{membership.tenant.name}</span>
                    <span className="mt-1 flex flex-wrap items-center gap-2">
                      <Badge>{membership.role_label}</Badge>
                      {membership.tenant.status === "trial" && membership.tenant.trial_days_remaining !== null ? (
                        <span className="text-xs text-muted-foreground">
                          Essai : {membership.tenant.trial_days_remaining} j restants
                        </span>
                      ) : null}
                    </span>
                  </span>

                  <ChevronRight className="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} aria-hidden />
                </button>
              </li>
            ))}
          </ul>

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