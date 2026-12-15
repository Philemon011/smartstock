"use client";

import { useState } from "react";
import {
  isNonZero,
  signedQuantity,
  varianceTone,
} from "@/components/stock-inventories/inventory-meta";
import { useActiveMembership } from "@/components/session/session-provider";
import { Badge } from "@/components/ui/badge";
import { SegmentedControl } from "@/components/ui/segmented-control";
import type { InventoryAllocation, InventoryLine, StockInventory } from "@/lib/api/stock-inventories";
import { parseDecimal } from "@/lib/decimal";
import { currencyDecimals, formatDate, formatMoney, formatQuantity } from "@/lib/format";
import { compare, subtract, toMoney, zero } from "@/lib/sale-math";
import { cn } from "@/lib/utils";

const FILTERS = [
  { value: "gaps", label: "Écarts" },
  { value: "all", label: "Toutes les lignes" },
] as const;

type Filter = (typeof FILTERS)[number]["value"];

function hasGap(line: InventoryLine): boolean {
  return line.counted_quantity !== null && isNonZero(line.variance);
}

function Lots({ line }: { line: InventoryLine }) {
  const allocations: InventoryAllocation[] = line.allocations ?? [];

  if (allocations.length === 0) return <span className="text-muted-foreground">—</span>;

  return (
    <ul className="space-y-1.5">
      {allocations.map((allocation) => (
        <li key={allocation.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
          <Badge>{allocation.lot.code}</Badge>
          <span
            className={cn("font-medium tabular-nums", allocation.direction === "out" ? "text-danger" : "text-success")}
          >
            {allocation.direction === "out" ? "−" : "+"}
            {formatQuantity(allocation.quantity)} {line.article.unit.symbol}
          </span>
          <span className="text-muted-foreground">
            {allocation.direction === "in" ? "nouveau lot" : "retiré du lot"}
            {allocation.lot.expiry_date ? ` · exp. ${formatDate(allocation.lot.expiry_date)}` : ""}
          </span>
        </li>
      ))}
    </ul>
  );
}

function Summary({ inventory, currency }: { inventory: StockInventory; currency: string }) {
  const decimals = currencyDecimals(currency);
  const gain = parseDecimal(inventory.total_gain ?? "0") ?? zero(decimals);
  const loss = parseDecimal(inventory.total_loss ?? "0") ?? zero(decimals);
  const positive = compare(gain, loss) >= 0;
  const net = positive ? subtract(gain, loss) : subtract(loss, gain);
  const isZero = compare(gain, loss) === 0;

  return (
    <div className="grid gap-px overflow-hidden rounded-xl border bg-border shadow-card sm:grid-cols-3">
      <div className="bg-card p-5">
        <p className="text-sm text-muted-foreground">Pertes valorisées</p>
        <p className="mt-2 text-2xl font-semibold tabular-nums tracking-display text-danger">
          {formatMoney(inventory.total_loss ?? "0", currency)}
        </p>
        <p className="mt-1 text-xs text-muted-foreground">Manques au coût d&apos;achat des lots</p>
      </div>
      <div className="bg-card p-5">
        <p className="text-sm text-muted-foreground">Gains valorisés</p>
        <p className="mt-2 text-2xl font-semibold tabular-nums tracking-display text-success">
          {formatMoney(inventory.total_gain ?? "0", currency)}
        </p>
        <p className="mt-1 text-xs text-muted-foreground">Excédents au dernier coût d&apos;achat</p>
      </div>
      <div className="bg-card p-5">
        <p className="text-sm text-muted-foreground">Solde net sur la valeur du stock</p>
        <p
          className={cn(
            "mt-2 text-2xl font-semibold tabular-nums tracking-display",
            isZero ? "text-foreground" : positive ? "text-success" : "text-danger",
          )}
        >
          {isZero ? "" : positive ? "+" : "−"}
          {formatMoney(toMoney(net, decimals), currency)}
        </p>
      </div>
    </div>
  );
}

export function InventoryResult({ inventory }: { inventory: StockInventory }) {
  const { tenant } = useActiveMembership();
  const lines = inventory.lines ?? [];
  const currency = tenant.currency;
  const showValues = inventory.total_loss !== undefined;

  const [filter, setFilter] = useState<Filter>("gaps");

  const gaps = lines.filter(hasGap);
  const visible = filter === "gaps" ? gaps : lines;

  return (
    <div className="space-y-6">
      {showValues ? <Summary inventory={inventory} currency={currency} /> : null}

      <section className="space-y-4 rounded-xl border bg-card p-6 shadow-card">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="text-lg">
            {filter === "gaps" ? `Écarts constatés (${gaps.length})` : `Lignes de l'inventaire (${lines.length})`}
          </h2>
          <SegmentedControl label="Filtrer les lignes" options={FILTERS} value={filter} onChange={setFilter} />
        </div>

        {visible.length === 0 ? (
          <p className="rounded-lg bg-success-soft p-4 text-sm text-success">
            Aucun écart : le comptage correspondait au stock du système.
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
                    {showValues ? <th className="pr-4 text-right font-medium">Valeur</th> : null}
                    <th className="font-medium">Lots touchés</th>
                  </tr>
                </thead>
                <tbody>
                  {visible.map((line) => (
                    <tr key={line.id} className="border-b align-top last:border-b-0">
                      <td className="py-4 pr-4">
                        <p className="font-medium text-foreground">{line.article.name}</p>
                        <p className="mt-0.5 text-xs text-muted-foreground">{line.article.code}</p>
                        {line.note ? <p className="mt-1 text-xs text-muted-foreground">{line.note}</p> : null}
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
                      {showValues ? (
                        <td
                          className={cn(
                            "py-4 pr-4 text-right tabular-nums",
                            varianceTone(line.variance_value),
                          )}
                        >
                          {line.variance_value != null && isNonZero(line.variance_value)
                            ? formatMoney(line.variance_value, currency)
                            : "—"}
                        </td>
                      ) : null}
                      <td className="py-4">
                        <Lots line={line} />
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

                  {showValues && line.variance_value != null && isNonZero(line.variance_value) ? (
                    <p className={cn("mt-3 text-sm font-medium tabular-nums", varianceTone(line.variance_value))}>
                      {formatMoney(line.variance_value, currency)}
                    </p>
                  ) : null}

                  {(line.allocations ?? []).length > 0 ? (
                    <div className="mt-3 border-t pt-3">
                      <Lots line={line} />
                    </div>
                  ) : null}
                </li>
              ))}
            </ul>
          </>
        )}
      </section>
    </div>
  );
}