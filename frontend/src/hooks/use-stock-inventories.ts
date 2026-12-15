"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useActiveMembership } from "@/components/session/session-provider";
import { listCategoryOptions } from "@/lib/api/category-options";
import {
  addInventoryLine,
  createStockInventory,
  deleteStockInventory,
  finishInventory,
  getStockInventory,
  listStockInventories,
  removeInventoryLine,
  reopenInventory,
  saveInventoryCounts,
  validateInventory,
  type InventoryCountInput,
  type StockInventory,
  type StockInventoryFilters,
  type StockInventoryInput,
} from "@/lib/api/stock-inventories";

export function useStockInventories(filters: StockInventoryFilters) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["stock-inventories", tenant.id, "list", filters],
    queryFn: ({ signal }) => listStockInventories(filters, signal),
    placeholderData: keepPreviousData,
  });
}

export function useStockInventory(id: string) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["stock-inventories", tenant.id, "detail", id],
    queryFn: ({ signal }) => getStockInventory(id, signal),
  });
}

export function useCategoryOptions(enabled: boolean) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["categories", tenant.id, "options"],
    queryFn: ({ signal }) => listCategoryOptions(signal),
    enabled,
  });
}

export function useStockInventoryMutations() {
  const { tenant } = useActiveMembership();
  const queryClient = useQueryClient();

  const store = (inventory: StockInventory) => {
    queryClient.setQueryData(["stock-inventories", tenant.id, "detail", inventory.id], inventory);
    void queryClient.invalidateQueries({ queryKey: ["stock-inventories", tenant.id, "list"] });
  };

  // Valider un inventaire corrige le stock : fiches articles, entrepôts, alertes, tableau de bord, listes de stock.
  const storeAndRefreshStock = async (inventory: StockInventory) => {
    store(inventory);

    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ["articles", tenant.id] }),
      queryClient.invalidateQueries({ queryKey: ["warehouses", tenant.id] }),
      queryClient.invalidateQueries({ queryKey: ["alerts", tenant.id] }),
      queryClient.invalidateQueries({ queryKey: ["dashboard", tenant.id] }),
      queryClient.invalidateQueries({ queryKey: ["stock-articles", tenant.id] }),
    ]);
  };

  return {
    create: useMutation({
      mutationFn: (input: StockInventoryInput) => createStockInventory(input),
      onSuccess: store,
    }),
    saveCounts: useMutation({
      mutationFn: ({ id, lines }: { id: string; lines: InventoryCountInput[] }) => saveInventoryCounts(id, lines),
      onSuccess: store,
    }),
    addLine: useMutation({
      mutationFn: ({ id, articleId }: { id: string; articleId: string }) => addInventoryLine(id, articleId),
      onSuccess: store,
    }),
    removeLine: useMutation({
      mutationFn: ({ id, lineId }: { id: string; lineId: string }) => removeInventoryLine(id, lineId),
      onSuccess: store,
    }),
    finish: useMutation({
      mutationFn: (id: string) => finishInventory(id),
      onSuccess: store,
    }),
    reopen: useMutation({
      mutationFn: (id: string) => reopenInventory(id),
      onSuccess: store,
    }),
    validate: useMutation({
      mutationFn: (id: string) => validateInventory(id),
      onSuccess: storeAndRefreshStock,
    }),
    remove: useMutation({
      mutationFn: (id: string) => deleteStockInventory(id),
      onSuccess: () => queryClient.invalidateQueries({ queryKey: ["stock-inventories", tenant.id] }),
    }),
  };
}