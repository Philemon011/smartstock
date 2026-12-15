"use client";

import { RotateCcw } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import {
  isNonZero,
  signedQuantity,
  varianceTone,
} from "@/components/stock-inventories/inventory-meta";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { useStockInventoryMutations } from "@/hooks/use-stock-inventories";
import { ApiError } from "@/lib/api/client";
import type { InventoryLine, StockInventory } from "@/lib/api/stock-inventories";
import { formatDate, formatQuantity } from "@/lib/format";
import { cn } from "@/lib/utils";

const FILTERS = [
  { value: "gaps", label: "Écarts" },
  { value: "all", label: "Toutes les lignes" },
] as const;

type Filter = (typeof FILTERS)[number]["value"];

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

function hasGap(line: InventoryLine): boolean {
  return line.counted_quantity !== null && isNonZero(line.variance);
}

function Stat({ label, value, tone }: { label: string; value: number; tone?: "danger" | "success" }) {
  return (
    <div className="bg-card p-5">
      <p className="text-sm text-muted-foreground">{label}</p>
      <p
        className={cn(
          "mt-2 text-3xl font-semibold tabular-nums tracking-display",
          tone === "danger" ? "text-danger" : tone === "success" ? "text-success" : "text-foreground",
        )}
      >
        {value}
      </p>
    </div>
  );
}

function Details({ line }: { line: InventoryLine }) {
  if (!line.note && !line.expiry_date) return <span className="text-muted-foreground">—</span>;

  return (
    <div className="space-y-0.5 text-xs text-muted-foreground">
      {line.note ? <p className="break-words text-foreground">{line.note}</p> : null}
      {line.expiry_date ? <p>Excédent expirant le {formatDate(line.expiry_date)}</p> : null}
    </div>
  );
}

export function InventoryReview({ inventory }: { inventory: StockInventory }) {
  const mutations = useStockInventoryMutations();
  const lines = inventory.lines ?? [];

  const [filter, setFilter] = useState<Filter>("gaps");
  const [validateOpen, setValidateOpen] = useState(false);
  const [validateError, setValidateError] = useState<string | null>(null);

  const counted = lines.filter((line) => line.counted_quantity !== null);
  const gaps = counted.filter(hasGap);
  const shortages = gaps.filter((line) => line.variance?.startsWith("-")).length;
  const surplus = gaps.length - shortages;
  const uncounted = lines.length - counted.length;

  const visible = filter === "gaps" ? gaps : lines;

  async function reopen() {
    try {
      await mutations.reopen.mutateAsync(inventory.id);
      toast.success("Comptage repris : vous pouvez corriger les quantités.");
    } catch (error) {
      toast.error(errorMessage(error));
    }
  }

  async function confirmValidate() {
    setValidateError(null);

    try {
      const validated = await mutations.validate.mutateAsync(inventory.id);

      toast.success(`Inventaire ${validated.number} validé : le stock est corrigé.`);
      setValidateOpen(false);
    } catch (error) {
      setValidateError(errorMessage(error));
    }
  }

  return (
    <div className="space-y-6">
      <Alert variant="warning" title="Revue des écarts">
        Vérifiez chaque écart avant de valider. Le stock n&apos;a pas encore été modifié : il ne le sera qu&apos;à la
        validation.
      </Alert>

      <div className="grid gap-px overflow-hidden rounded-xl border bg-border shadow-card sm:grid-cols-4">
        <Stat label="Articles comptés" value={counted.length} />
        <Stat label="Manques" value={shortages} tone={shortages > 0 ? "danger" : undefined} />
        <Stat label="Excédents" value={surplus} tone={surplus > 0 ? "success" : undefined} />
        <Stat label="Non comptés" value={uncounted} />
      </div>

      <section className="space-y-4 rounded-xl border bg-card p-6 shadow-card">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="text-lg">Lignes de l&apos;inventaire</h2>
          <SegmentedControl label="Filtrer les lignes" options={FILTERS} value={filter} onChange={setFilter} />
        </div>

        {visible.length === 0 ? (
          <p className="rounded-lg bg-success-soft p-4 text-sm text-success">
            Aucun écart : le comptage correspond au stock du système.
          </p>
        ) : (
          <>
            <div className="hidden overflow-x-auto md:block">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="border-b text-xs text-muted-foreground">
                    <th className="h-11 pr-4 font-medium">Article</th>
                    <th className="pr-4 text-right font-medium">Théorique</th>
                    <th className="pr-4 text-right font-medium">Compté</th>
                    <th className="pr-4 text-right font-medium">Écart</th>
                    <th className="font-medium">Détails</th>
                  </tr>
                </thead>
                <tbody>
                  {visible.map((line) => (
                    <tr key={line.id} className="border-b align-top last:border-b-0">
                      <td className="py-4 pr-4">
                        <p className="font-medium text-foreground">{line.article.name}</p>
                        <p className="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground">
                          {line.article.code}
                          {line.is_manual ? <Badge>Ajouté</Badge> : null}
                        </p>
                      </td>
                      <td className="py-4 pr-4 text-right tabular-nums text-muted-foreground">
                        {line.system_quantity !== undefined
                          ? `${formatQuantity(line.system_quantity)} ${line.article.unit.symbol}`
                          : "—"}
                      </td>
                      <td className="py-4 pr-4 text-right font-medium tabular-nums text-foreground">
                        {line.counted_quantity !== null
                          ? `${formatQuantity(line.counted_quantity)} ${line.article.unit.symbol}`
                          : "Non compté"}
                      </td>
                      <td className={cn("py-4 pr-4 text-right font-medium tabular-nums", varianceTone(line.variance))}>
                        {line.counted_quantity !== null && line.variance != null
                          ? `${signedQuantity(line.variance)} ${line.article.unit.symbol}`
                          : "—"}
                      </td>
                      <td className="py-4">
                        <Details line={line} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <ul className="space-y-3 md:hidden">
              {visible.map((line) => (
                <li key={line.id} className="rounded-lg border bg-background p-4">
                  <p className="font-medium text-foreground">{line.article.name}</p>
                  <p className="mt-0.5 text-xs text-muted-foreground">{line.article.code}</p>

                  <dl className="mt-3 grid grid-cols-3 gap-3 text-sm">
                    <div>
                      <dt className="text-muted-foreground">Théorique</dt>
                      <dd className="mt-1 tabular-nums text-foreground">
                        {line.system_quantity !== undefined ? formatQuantity(line.system_quantity) : "—"}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-muted-foreground">Compté</dt>
                      <dd className="mt-1 font-medium tabular-nums text-foreground">
                        {line.counted_quantity !== null ? formatQuantity(line.counted_quantity) : "—"}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-muted-foreground">Écart</dt>
                      <dd className={cn("mt-1 font-medium tabular-nums", varianceTone(line.variance))}>
                        {line.counted_quantity !== null && line.variance != null ? signedQuantity(line.variance) : "—"}
                      </dd>
                    </div>
                  </dl>

                  {line.note || line.expiry_date ? (
                    <div className="mt-3 border-t pt-3">
                      <Details line={line} />
                    </div>
                  ) : null}
                </li>
              ))}
            </ul>
          </>
        )}
      </section>

      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Button variant="secondary" size="lg" loading={mutations.reopen.isPending} onClick={() => void reopen()}>
          <RotateCcw strokeWidth={1.5} aria-hidden />
          Reprendre le comptage
        </Button>
        <Button
          size="lg"
          onClick={() => {
            setValidateError(null);
            setValidateOpen(true);
          }}
        >
          Valider l&apos;inventaire
        </Button>
      </div>

      <ConfirmDialog
        open={validateOpen}
        onOpenChange={(open) => {
          if (!open && !mutations.validate.isPending) setValidateOpen(false);
        }}
        title="Valider cet inventaire ?"
        description={`Le stock de « ${inventory.warehouse.name} » est corrigé tout de suite : les manques sortent des lots (celui qui expire en premier d'abord), les excédents créent un lot au dernier coût d'achat. Cette action est définitive : en cas d'erreur, on corrige par un nouvel inventaire.`}
        confirmLabel="Valider l'inventaire"
        pending={mutations.validate.isPending}
        onConfirm={() => void confirmValidate()}
        error={validateError}
      >
        <dl className="space-y-2 rounded-lg bg-accent/60 p-4 text-sm">
          <div className="flex justify-between gap-4">
            <dt className="text-muted-foreground">Manques à retirer du stock</dt>
            <dd className="font-medium tabular-nums text-foreground">{shortages}</dd>
          </div>
          <div className="flex justify-between gap-4">
            <dt className="text-muted-foreground">Excédents à ajouter</dt>
            <dd className="font-medium tabular-nums text-foreground">{surplus}</dd>
          </div>
          <div className="flex justify-between gap-4">
            <dt className="text-muted-foreground">Non comptés (inchangés)</dt>
            <dd className="font-medium tabular-nums text-foreground">{uncounted}</dd>
          </div>
        </dl>
      </ConfirmDialog>
    </div>
  );
}