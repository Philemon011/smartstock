import type { Metadata } from "next";
import { PageHeader } from "@/components/app/page-header";
import { InventoryForm } from "@/components/stock-inventories/inventory-form";

export const metadata: Metadata = {
  title: "Nouvel inventaire",
};

export default function NewStockInventoryPage() {
  return (
    <div className="max-w-3xl space-y-8">
      <PageHeader
        title="Nouvel inventaire"
        description="Choisissez l'entrepôt et ce que vous comptez. Le stock n'est modifié qu'à la validation."
      />
      <InventoryForm />
    </div>
  );
}