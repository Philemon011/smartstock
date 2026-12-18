"use client";

import { useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useCallback } from "react";
import { toast } from "sonner";
import { useSession } from "@/components/session/session-provider";
import type { Membership } from "@/lib/api/auth";

/**
 * Change d'entreprise : le cache est vidé (rien de l'ancienne entreprise ne doit rester affiché),
 * puis on revient au tableau de bord, sauf pour l'écran de choix qui garde la page demandée.
 */
export function useSwitchTenant() {
  const router = useRouter();
  const queryClient = useQueryClient();
  const { switchTenant } = useSession();

  return useCallback(
    (membership: Membership, options: { goHome?: boolean } = {}) => {
      const { goHome = true } = options;

      queryClient.clear();
      switchTenant(membership.tenant.id);

      if (goHome) {
        router.replace("/");
        toast.success(`Vous travaillez maintenant sur « ${membership.tenant.name} ».`);
      }
    },
    [queryClient, router, switchTenant],
  );
}