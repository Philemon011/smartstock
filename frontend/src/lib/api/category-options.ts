import { apiRequest } from "./client";

export type CategoryOption = { id: string; label: string };

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

/** Aplatit une liste ou un arbre de catégories : « Épicerie › Riz ». */
function collect(nodes: unknown, path: string | null, out: CategoryOption[]): void {
  if (!Array.isArray(nodes)) return;

  for (const node of nodes) {
    if (!isRecord(node) || typeof node.id !== "string" || typeof node.name !== "string") continue;

    const label = path ? `${path} › ${node.name}` : node.name;

    out.push({ id: node.id, label });
    collect(node.children, label, out);
  }
}

export async function listCategoryOptions(signal?: AbortSignal): Promise<CategoryOption[]> {
  const response = await apiRequest<{ data?: unknown }>("/api/v1/categories", { signal });
  const options: CategoryOption[] = [];

  collect(response.data, null, options);

  return options;
}