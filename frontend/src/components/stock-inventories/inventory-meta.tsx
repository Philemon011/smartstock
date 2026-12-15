import { Badge } from "@/components/ui/badge";
import type { InventoryStatus, StockInventory } from "@/lib/api/stock-inventories";
import { formatQuantity } from "@/lib/format";

export function InventoryStatusBadge({ status, label }: { status: InventoryStatus; label: string }) {
  const variant = status === "validated" ? "success" : status === "counting" ? "warning" : undefined;

  return <Badge variant={variant}>{label}</Badge>;
}

export function scopeLabel(inventory: Pick<StockInventory, "scope" | "category">): string {
  if (inventory.scope === "category") return `Catégorie : ${inventory.category?.name ?? "—"}`;
  if (inventory.scope === "selection") return "Sélection d'articles";

  return "Tout le stock";
}

export function isNonZero(value: string | null | undefined): boolean {
  return value != null && /[1-9]/.test(value);
}

/** « -5 » devient « −5 », « 5 » devient « +5 », zéro reste « 0 ». */
export function signedQuantity(value: string): string {
  if (!isNonZero(value)) return "0";

  return value.startsWith("-") ? `−${formatQuantity(value.slice(1))}` : `+${formatQuantity(value)}`;
}

export function varianceTone(value: string | null | undefined): string {
  if (!isNonZero(value)) return "text-muted-foreground";

  return value?.startsWith("-") ? "text-danger" : "text-success";
}

/** Recherche sans accents ni majuscules. */
export function searchKey(text: string): string {
  return text.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
}

export function InventoryProgress({ counted, total }: { counted: number; total: number }) {
  const percent = total === 0 ? 0 : Math.round((counted / total) * 100);

  return (
    <div className="min-w-32">
      <div className="flex items-baseline justify-between gap-3 text-xs text-muted-foreground">
        <span className="tabular-nums text-foreground">
          {counted} / {total}
        </span>
        <span className="tabular-nums">{percent} %</span>
      </div>
      <div
        role="progressbar"
        aria-valuenow={counted}
        aria-valuemin={0}
        aria-valuemax={total}
        className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-muted"
      >
        <div
          className="h-full rounded-full bg-primary transition-[width] duration-300 ease-smooth"
          style={{ width: `${percent}%` }}
        />
      </div>
    </div>
  );
}