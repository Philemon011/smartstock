import type { Metadata } from "next";
import { InventoryDetail } from "@/components/stock-inventories/inventory-detail";

export const metadata: Metadata = {
  title: "Inventaire",
};

export default async function StockInventoryPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;

  return <InventoryDetail id={id} />;
}