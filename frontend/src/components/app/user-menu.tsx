"use client";

import * as DropdownMenu from "@radix-ui/react-dropdown-menu";
import { Check, LogOut, UserRound } from "lucide-react";
import { useRouter } from "next/navigation";
import { useSession } from "@/components/session/session-provider";
import { pickerContentStyles } from "@/components/ui/control-styles";
import { useSwitchTenant } from "@/hooks/use-switch-tenant";
import { currentMembership, initials } from "@/lib/session";
import { cn } from "@/lib/utils";

const ITEM_STYLES =
  "flex h-9 cursor-pointer select-none items-center gap-2.5 rounded-sm px-3 text-sm text-foreground outline-none transition-colors duration-150 data-[highlighted]:bg-accent";

export function UserMenu() {
  const router = useRouter();
  const { session, signOut } = useSession();
  const switchTo = useSwitchTenant();

  if (session.status !== "authenticated") {
    return null;
  }

  const { user, memberships } = session.me;
  const activeId = currentMembership(session.me)?.tenant.id ?? null;
  const switchable = memberships.filter((membership) => membership.status === "active");

  return (
    <DropdownMenu.Root modal={false}>
      <DropdownMenu.Trigger asChild>
        <button
          type="button"
          aria-label="Menu du compte"
          className="flex size-10 items-center justify-center rounded-full bg-accent text-sm font-medium text-foreground outline-none transition-[background-color,box-shadow] duration-200 ease-smooth hover:bg-accent/70 focus-visible:ring-4 focus-visible:ring-ring/15 data-[state=open]:ring-4 data-[state=open]:ring-ring/15"
        >
          {initials(user.name)}
        </button>
      </DropdownMenu.Trigger>

      <DropdownMenu.Portal>
        <DropdownMenu.Content
          align="end"
          sideOffset={8}
          className={cn(
            pickerContentStyles,
            "w-64 origin-[var(--radix-dropdown-menu-content-transform-origin)] p-1",
          )}
        >
          <div className="px-3 py-2.5">
            <p className="truncate text-sm font-medium text-foreground">{user.name}</p>
            <p className="truncate text-xs text-muted-foreground">{user.email}</p>
          </div>

          <DropdownMenu.Separator className="my-1 h-px bg-border" />

          {switchable.length > 1 ? (
            <>
              <DropdownMenu.Label className="px-3 pb-1 pt-2 text-xs font-medium text-subtle-foreground">
                Entreprise
              </DropdownMenu.Label>

              {switchable.map((membership) => {
                const isActive = membership.tenant.id === activeId;

                return (
                  <DropdownMenu.Item
                    key={membership.tenant.id}
                    onSelect={() => {
                      if (isActive) return;

                      // Le menu se ferme d'abord, puis on bascule : évite de bloquer la page.
                      window.setTimeout(() => switchTo(membership), 50);
                    }}
                    className={ITEM_STYLES}
                  >
                    <span className="min-w-0 flex-1">
                      <span className="block truncate">{membership.tenant.name}</span>
                      <span className="block truncate text-xs text-muted-foreground">{membership.role_label}</span>
                    </span>
                    {isActive ? (
                      <Check className="size-4 shrink-0 text-primary" strokeWidth={2} aria-label="Entreprise active" />
                    ) : null}
                  </DropdownMenu.Item>
                );
              })}

              <DropdownMenu.Separator className="my-1 h-px bg-border" />
            </>
          ) : null}

          <DropdownMenu.Item onSelect={() => router.push("/account")} className={ITEM_STYLES}>
            <UserRound className="size-4 text-muted-foreground" strokeWidth={1.5} aria-hidden />
            Mon compte
          </DropdownMenu.Item>

          <DropdownMenu.Item onSelect={() => void signOut()} className={ITEM_STYLES}>
            <LogOut className="size-4 text-muted-foreground" strokeWidth={1.5} aria-hidden />
            Se déconnecter
          </DropdownMenu.Item>
        </DropdownMenu.Content>
      </DropdownMenu.Portal>
    </DropdownMenu.Root>
  );
}