"use client";

import { ArrowLeft, ClipboardCheck, Printer, Trash2 } from "lucide-react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { InventoryCount } from "@/components/stock-inventories/inventory-count";
import {
  InventoryStatusBadge,
  scopeLabel,
} from "@/components/stock-inventories/inventory-meta";
import { InventoryResult } from "@/components/stock-inventories/inventory-result";
import { InventoryReview } from "@/components/stock-inventories/inventory-review";
import { useActiveMembership } from "@/components/session/session-provider";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { EmptyState } from "@/components/ui/empty-state";
import { Skeleton } from "@/components/ui/skeleton";
import { useStockInventory, useStockInventoryMutations } from "@/hooks/use-stock-inventories";
import { ApiError } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

export function InventoryDetail({ id }: { id: string }) {
  const router = useRouter();
  const { abilities } = useActiveMembership();
  const query = useStockInventory(id);
  const mutations = useStockInventoryMutations();
  const [deleteOpen, setDeleteOpen] = useState(false);

  if (!abilities.manage_stock) {
    return (
      <Alert variant="danger" title="Accès réservé">
        Seuls le propriétaire, les administrateurs et les gestionnaires de stock peuvent gérer les inventaires.
      </Alert>
    );
  }

  if (query.isPending) {
    return (
      <div className="space-y-6">
        <Skeleton className="h-8 w-40" />
        <Skeleton className="h-28 w-full rounded-xl" />
        <Skeleton className="h-64 w-full rounded-xl" />
      </div>
    );
  }

  if (query.isError) {
    const notFound = query.error instanceof ApiError && query.error.status === 404;

    return notFound ? (
      <EmptyState
        icon={ClipboardCheck}
        title="Inventaire introuvable"
        description="Cet inventaire n'existe pas ou a été supprimé."
        action={
          <Link href="/stock-inventories" className={buttonVariants({ variant: "secondary" })}>
            Retour aux inventaires
          </Link>
        }
      />
    ) : (
      <div className="space-y-4">
        <Alert variant="danger" title="Impossible de charger l'inventaire">
          {errorMessage(query.error)}
        </Alert>
        <Button variant="secondary" onClick={() => void query.refetch()}>
          Réessayer
        </Button>
      </div>
    );
  }

  const inventory = query.data;
  const validated = inventory.status === "validated";

  async function remove() {
    try {
      await mutations.remove.mutateAsync(inventory.id);
      toast.success("Inventaire supprimé.");
      router.replace("/stock-inventories");
    } catch (error) {
      toast.error(errorMessage(error));
      setDeleteOpen(false);
    }
  }

  return (
    <div className="space-y-8">
      <Link
        href="/stock-inventories"
        className="inline-flex items-center gap-2 text-sm text-muted-foreground transition-colors duration-200 ease-smooth hover:text-foreground"
      >
        <ArrowLeft className="size-4" strokeWidth={1.5} aria-hidden />
        Inventaires
      </Link>

      <header className="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
        <div className="space-y-2">
          <h1 className="text-3xl">{inventory.number ?? "Inventaire en cours"}</h1>
          <div className="flex flex-wrap items-center gap-2">
            <InventoryStatusBadge status={inventory.status} label={inventory.status_label} />
            {inventory.blind ? <Badge>À l&apos;aveugle</Badge> : null}
            <span className="text-sm text-muted-foreground">
              {inventory.warehouse.name} · {scopeLabel(inventory)}
            </span>
          </div>
          <p className="text-sm text-muted-foreground">
            {inventory.created_at ? `Ouvert le ${formatDateTime(inventory.created_at)}` : ""}
            {inventory.created_by ? ` par ${inventory.created_by}` : ""}
            {inventory.validated_at
              ? ` · validé le ${formatDateTime(inventory.validated_at)}${inventory.validated_by ? ` par ${inventory.validated_by}` : ""}`
              : ""}
          </p>
          {inventory.notes ? <p className="max-w-2xl text-sm text-muted-foreground">{inventory.notes}</p> : null}
        </div>

        <div className="flex flex-wrap gap-2">
          {inventory.status !== "counting" ? (
            <Link
              href={`/stock-inventories/${inventory.id}/sheet`}
              className={buttonVariants({ variant: "secondary" })}
            >
              <span className="inline-flex items-center gap-2">
                <Printer className="size-4" strokeWidth={1.5} aria-hidden />
                {validated ? "Compte rendu" : "Imprimer"}
              </span>
            </Link>
          ) : null}

          {inventory.can.delete ? (
            <Button variant="destructive" onClick={() => setDeleteOpen(true)}>
              <Trash2 strokeWidth={1.5} aria-hidden />
              Supprimer
            </Button>
          ) : null}
        </div>
      </header>

      {inventory.status === "counting" ? <InventoryCount inventory={inventory} /> : null}
      {inventory.status === "review" ? <InventoryReview inventory={inventory} /> : null}
      {validated ? <InventoryResult inventory={inventory} /> : null}

      <ConfirmDialog
        open={deleteOpen}
        onOpenChange={(open) => {
          if (!open && !mutations.remove.isPending) setDeleteOpen(false);
        }}
        title="Supprimer cet inventaire ?"
        description="Cet inventaire et les quantités saisies seront supprimés définitivement. Le stock n'est pas concerné : il n'a pas été modifié."
        confirmLabel="Supprimer"
        destructive
        pending={mutations.remove.isPending}
        onConfirm={() => void remove()}
      />
    </div>
  );
}