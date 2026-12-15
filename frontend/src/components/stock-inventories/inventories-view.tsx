"use client";

import { ClipboardCheck, Plus, SearchX } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { PageHeader } from "@/components/app/page-header";
import { useActiveMembership } from "@/components/session/session-provider";
import {
  InventoryProgress,
  InventoryStatusBadge,
  scopeLabel,
} from "@/components/stock-inventories/inventory-meta";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { Pagination } from "@/components/ui/pagination";
import { SearchInput } from "@/components/ui/search-input";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { Select } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { useDebouncedValue } from "@/hooks/use-debounced-value";
import { useStockInventories } from "@/hooks/use-stock-inventories";
import { useWarehouses } from "@/hooks/use-warehouses";
import { ApiError } from "@/lib/api/client";
import type { StockInventory, StockInventoryFilters } from "@/lib/api/stock-inventories";
import { formatDateTime } from "@/lib/format";
import { cn } from "@/lib/utils";

const ALL = "__all__";

const STATUS_OPTIONS = [
  { value: "all", label: "Tous" },
  { value: "counting", label: "En comptage" },
  { value: "review", label: "À valider" },
  { value: "validated", label: "Validés" },
] as const;

function errorMessage(error: unknown): string {
  return error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.";
}

function ListSkeleton() {
  return (
    <div className="space-y-3">
      {Array.from({ length: 5 }).map((_, index) => (
        <Skeleton key={index} className="h-16 w-full rounded-xl" />
      ))}
    </div>
  );
}

function InventoryTitle({ inventory }: { inventory: StockInventory }) {
  return (
    <Link
      href={`/stock-inventories/${inventory.id}`}
      className="font-medium text-foreground underline-offset-4 hover:underline"
    >
      {inventory.number ?? "Inventaire en cours"}
    </Link>
  );
}

function InventoryTable({ inventories }: { inventories: StockInventory[] }) {
  return (
    <div className="hidden overflow-hidden rounded-xl border bg-card shadow-card md:block">
      <Table>
        <TableHeader>
          <TableRow className="hover:bg-transparent">
            <TableHead>Inventaire</TableHead>
            <TableHead>Entrepôt</TableHead>
            <TableHead className="hidden lg:table-cell">Portée</TableHead>
            <TableHead>Progression</TableHead>
            <TableHead>Statut</TableHead>
          </TableRow>
        </TableHeader>

        <TableBody>
          {inventories.map((inventory) => (
            <TableRow key={inventory.id}>
              <TableCell>
                <InventoryTitle inventory={inventory} />
                {inventory.created_at ? (
                  <p className="mt-0.5 text-xs text-muted-foreground">
                    {formatDateTime(inventory.created_at)}
                    {inventory.created_by ? ` · ${inventory.created_by}` : ""}
                  </p>
                ) : null}
              </TableCell>

              <TableCell className="text-foreground">{inventory.warehouse.name}</TableCell>

              <TableCell className="hidden text-muted-foreground lg:table-cell">
                {scopeLabel(inventory)}
                {inventory.blind ? <span className="ml-2 align-middle"><Badge>À l&apos;aveugle</Badge></span> : null}
              </TableCell>

              <TableCell>
                <InventoryProgress counted={inventory.counted_count ?? 0} total={inventory.lines_count ?? 0} />
              </TableCell>

              <TableCell>
                <InventoryStatusBadge status={inventory.status} label={inventory.status_label} />
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  );
}

function InventoryCards({ inventories }: { inventories: StockInventory[] }) {
  return (
    <ul className="space-y-3 md:hidden">
      {inventories.map((inventory) => (
        <li key={inventory.id} className="rounded-xl border bg-card p-4 shadow-card">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0 space-y-1">
              <InventoryTitle inventory={inventory} />
              <p className="text-xs text-muted-foreground">
                {inventory.warehouse.name} · {scopeLabel(inventory)}
              </p>
            </div>

            <InventoryStatusBadge status={inventory.status} label={inventory.status_label} />
          </div>

          <div className="mt-4">
            <InventoryProgress counted={inventory.counted_count ?? 0} total={inventory.lines_count ?? 0} />
          </div>
        </li>
      ))}
    </ul>
  );
}

export function InventoriesView() {
  const { abilities } = useActiveMembership();

  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<StockInventoryFilters["status"]>("all");
  const [warehouseId, setWarehouseId] = useState<string>(ALL);
  const [page, setPage] = useState(1);

  const debouncedSearch = useDebouncedValue(search, 300);

  const filters: StockInventoryFilters = {
    search: debouncedSearch.trim(),
    status,
    warehouseId: warehouseId === ALL ? null : warehouseId,
    page,
  };

  const hasFilters = filters.search !== "" || status !== "all" || warehouseId !== ALL;

  const query = useStockInventories(filters);
  const warehouses = useWarehouses({ search: "", status: "all" });

  const inventories = query.data?.data ?? [];
  const canCreate = query.data?.meta.can.create ?? false;

  const warehouseOptions = [
    { value: ALL, label: "Tous les entrepôts" },
    ...(warehouses.data?.data ?? []).map((item) => ({ value: item.id, label: item.name })),
  ];

  function resetFilters() {
    setSearch("");
    setStatus("all");
    setWarehouseId(ALL);
    setPage(1);
  }

  if (!abilities.manage_stock) {
    return (
      <Alert variant="danger" title="Accès réservé">
        Seuls le propriétaire, les administrateurs et les gestionnaires de stock peuvent gérer les inventaires.
      </Alert>
    );
  }

  const createButton = canCreate ? (
    <Link href="/stock-inventories/new" className={buttonVariants()}>
      <span className="inline-flex items-center gap-2">
        <Plus className="size-4" strokeWidth={1.5} aria-hidden />
        Nouvel inventaire
      </span>
    </Link>
  ) : null;

  return (
    <div className="space-y-8">
      <PageHeader
        title="Inventaires"
        description="Comptez ce qu'il y a vraiment en rayon et corrigez le stock des écarts, avec toute la traçabilité."
        actions={createButton}
      />

      <div className="space-y-3">
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
          <SearchInput
            size="lg"
            aria-label="Rechercher un inventaire"
            placeholder="N° d'inventaire"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value);
              setPage(1);
            }}
            className="lg:w-80"
          />

          <div className="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
            <SegmentedControl
              label="Filtrer par statut"
              options={STATUS_OPTIONS}
              value={status}
              onChange={(value) => {
                setStatus(value);
                setPage(1);
              }}
            />
          </div>
        </div>

        <div className="sm:w-72">
          <Select
            size="lg"
            options={warehouseOptions}
            value={warehouseId}
            onValueChange={(value) => {
              setWarehouseId(value);
              setPage(1);
            }}
          />
        </div>
      </div>

      {query.isPending ? (
        <ListSkeleton />
      ) : query.isError && !query.data ? (
        <div className="space-y-4">
          <Alert variant="danger" title="Impossible de charger les inventaires">
            {errorMessage(query.error)}
          </Alert>
          <Button variant="secondary" onClick={() => void query.refetch()}>
            Réessayer
          </Button>
        </div>
      ) : inventories.length === 0 ? (
        hasFilters ? (
          <EmptyState
            icon={SearchX}
            title="Aucun résultat"
            description="Aucun inventaire ne correspond à votre recherche."
            action={
              <Button variant="secondary" onClick={resetFilters}>
                Réinitialiser les filtres
              </Button>
            }
          />
        ) : (
          <EmptyState
            icon={ClipboardCheck}
            title="Aucun inventaire"
            description="Lancez un premier comptage : le stock de l'entrepôt est corrigé des écarts à la validation."
            action={createButton}
          />
        )
      ) : (
        <div className="space-y-5">
          <div className={cn("transition-opacity duration-200", query.isPlaceholderData && "opacity-60")}>
            <InventoryTable inventories={inventories} />
            <InventoryCards inventories={inventories} />
          </div>

          {query.data ? (
            <Pagination
              meta={query.data.meta}
              itemLabel={{ singular: "inventaire", plural: "inventaires" }}
              onPageChange={setPage}
            />
          ) : null}
        </div>
      )}
    </div>
  );
}