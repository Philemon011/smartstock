"use client";

import { PageHeader } from "@/components/app/page-header";
import { PasswordChangeForm } from "@/components/account/password-change-form";
import { useActiveMembership, useSession } from "@/components/session/session-provider";
import { Badge } from "@/components/ui/badge";
import { currentMembership } from "@/lib/session";
import { Button } from "@/components/ui/button";
import { useSwitchTenant } from "@/hooks/use-switch-tenant";

function Detail({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="mt-1 break-all text-sm font-medium text-foreground">{children}</dd>
    </div>
  );
}

export function AccountView() {
  const { session } = useSession();
  const active = useActiveMembership();
  const switchTo = useSwitchTenant();

  if (session.status !== "authenticated") return null;

  const { user, memberships } = session.me;
  const activeId = currentMembership(session.me)?.tenant.id ?? active.tenant.id;

  return (
    <div className="max-w-3xl space-y-8">
      <PageHeader title="Mon compte" description="Vos informations de connexion et la sécurité de votre accès." />

      <section className="rounded-xl border bg-card p-6 shadow-card">
        <h2 className="text-lg">Informations</h2>

        <dl className="mt-5 grid gap-5 sm:grid-cols-2">
          <Detail label="Nom">{user.name}</Detail>
          <Detail label="Identifiant de connexion">{user.email}</Detail>
        </dl>
      </section>

      <section className="rounded-xl border bg-card p-6 shadow-card">
        <h2 className="text-lg">Mes entreprises</h2>
        <p className="mt-1 text-sm text-muted-foreground">
          Les entreprises auxquelles vous avez accès, et votre rôle dans chacune.
        </p>

        <ul className="mt-5 divide-y">
          {memberships.map((membership) => (
            <li
              key={membership.tenant.id}
              className="flex flex-wrap items-center justify-between gap-3 py-3.5 first:pt-0 last:pb-0"
            >
              <div className="min-w-0">
                <p className="break-words text-sm font-medium text-foreground">{membership.tenant.name}</p>
                <p className="mt-0.5 text-xs text-muted-foreground">{membership.role_label}</p>
              </div>

                            <div className="flex items-center gap-2">
                {membership.tenant.id === activeId ? <Badge variant="success">Entreprise active</Badge> : null}
                {membership.status === "suspended" ? <Badge variant="warning">Accès suspendu</Badge> : null}
                {membership.tenant.id !== activeId && membership.status === "active" ? (
                  <Button variant="secondary" size="sm" onClick={() => switchTo(membership)}>
                    Utiliser cette entreprise
                  </Button>
                ) : null}
              </div>
            </li>
          ))}
        </ul>
      </section>

      <section className="rounded-xl border bg-card p-6 shadow-card">
        <h2 className="text-lg">Mot de passe</h2>
        <p className="mt-1 text-sm text-muted-foreground">
          Changez-le régulièrement ou si vous pensez qu&apos;il a été découvert. Vos connexions sur les autres
          appareils seront fermées.
        </p>

        <div className="mt-6 max-w-md">
          <PasswordChangeForm mode="voluntary" />
        </div>
      </section>
    </div>
  );
}