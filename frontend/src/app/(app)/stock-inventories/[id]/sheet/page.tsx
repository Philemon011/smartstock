import type { Metadata } from "next";
import { InventorySheet } from "@/components/stock-inventories/inventory-sheet";

export const metadata: Metadata = {
  title: "Feuille de comptage",
};

export default async function StockInventorySheetPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;

  return <InventorySheet id={id} />;
}