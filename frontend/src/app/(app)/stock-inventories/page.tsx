import type { Metadata } from "next";
import { InventoriesView } from "@/components/stock-inventories/inventories-view";

export const metadata: Metadata = {
  title: "Inventaires",
};

export default function StockInventoriesPage() {
  return <InventoriesView />;
}