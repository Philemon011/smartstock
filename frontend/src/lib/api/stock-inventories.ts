import { apiRequest } from "./client";
import type { PaginationMeta } from "./pagination";

export type InventoryStatus = "counting" | "review" | "validated";
export type InventoryScope = "all" | "category" | "selection";

export type InventoryAllocation = {
  id: string;
  direction: "in" | "out";
  lot: { id: string; code: string; expiry_date: string | null };
  quantity: string;
  /** Présents seulement pour les rôles qui voient les coûts. */
  unit_cost?: string;
  value?: string;
};

export type InventoryLine = {
  id: string;
  article: {
    id: string;
    code: string;
    name: string;
    track_expiry: boolean;
    unit: { symbol: string; allows_decimals: boolean };
  };
  is_manual: boolean;
  /** Absent pendant un comptage à l'aveugle. */
  system_quantity?: string;
  counted_quantity: string | null;
  counted_at: string | null;
  note: string | null;
  expiry_date: string | null;
  /** Absent pendant un comptage à l'aveugle ; null tant que la ligne n'est pas comptée. */
  variance?: string | null;
  variance_value?: string | null;
  /** Renseigné seulement une fois l'inventaire validé. */
  allocations?: InventoryAllocation[];
};

export type InventoryAbilities = {
  count: boolean;
  finish: boolean;
  reopen: boolean;
  validate: boolean;
  delete: boolean;
};

export type StockInventory = {
  id: string;
  number: string | null;
  status: InventoryStatus;
  status_label: string;
  warehouse: { id: string; name: string };
  scope: InventoryScope;
  category: { id: string; name: string } | null;
  blind: boolean;
  notes: string | null;
  lines_count?: number;
  counted_count?: number;
  /** Présents seulement après validation, pour les rôles qui voient les coûts. */
  total_gain?: string;
  total_loss?: string;
  created_by?: string | null;
  created_at: string | null;
  validated_at: string | null;
  validated_by?: string | null;
  lines?: InventoryLine[];
  can: InventoryAbilities;
};

export type StockInventoryList = {
  data: StockInventory[];
  meta: PaginationMeta & { can: { create: boolean } };
};

export type StockInventoryInput = {
  warehouse_id: string;
  scope: InventoryScope;
  category_id: string | null;
  article_ids: string[] | null;
  blind: boolean;
  notes: string | null;
};

export type InventoryCountInput = {
  id: string;
  counted_quantity: string | null;
  note: string | null;
  expiry_date: string | null;
};

export type StockInventoryFilters = {
  search: string;
  status: "all" | InventoryStatus;
  warehouseId: string | null;
  page: number;
};

const BASE = "/api/v1/stock-inventories";

type One = { data: StockInventory };

export function listStockInventories(
  filters: StockInventoryFilters,
  signal?: AbortSignal,
): Promise<StockInventoryList> {
  const params = new URLSearchParams();

  if (filters.search) params.set("search", filters.search);
  if (filters.status !== "all") params.set("status", filters.status);
  if (filters.warehouseId) params.set("warehouse_id", filters.warehouseId);
  if (filters.page > 1) params.set("page", String(filters.page));

  const query = params.toString();

  return apiRequest<StockInventoryList>(query ? `${BASE}?${query}` : BASE, { signal });
}

export async function getStockInventory(id: string, signal?: AbortSignal): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}`, { signal })).data;
}

export async function createStockInventory(input: StockInventoryInput): Promise<StockInventory> {
  return (await apiRequest<One>(BASE, { method: "POST", body: input })).data;
}

export async function saveInventoryCounts(id: string, lines: InventoryCountInput[]): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/lines`, { method: "PUT", body: { lines } })).data;
}

export async function addInventoryLine(id: string, articleId: string): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/lines`, { method: "POST", body: { article_id: articleId } })).data;
}

export async function removeInventoryLine(id: string, lineId: string): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/lines/${lineId}`, { method: "DELETE" })).data;
}

export async function finishInventory(id: string): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/finish`, { method: "POST" })).data;
}

export async function reopenInventory(id: string): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/reopen`, { method: "POST" })).data;
}

export async function validateInventory(id: string): Promise<StockInventory> {
  return (await apiRequest<One>(`${BASE}/${id}/validate`, { method: "POST" })).data;
}

export function deleteStockInventory(id: string): Promise<null> {
  return apiRequest<null>(`${BASE}/${id}`, { method: "DELETE" });
}