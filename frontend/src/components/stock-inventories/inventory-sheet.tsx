"use client";

import { ArrowLeft, ClipboardCheck, Printer } from "lucide-react";
import Link from "next/link";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { scopeLabel, signedQuantity } from "@/components/stock-inventories/inventory-meta";
import { useActiveMembership } from "@/components/session/session-provider";
import { Alert } from "@/components/ui/alert";
import { Button, buttonVariants } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { Skeleton } from "@/components/ui/skeleton";
import { useCompanyProfile } from "@/hooks/use-company-profile";
import { useStockInventory } from "@/hooks/use-stock-inventories";
import { ApiError } from "@/lib/api/client";
import type { StockInventory } from "@/lib/api/stock-inventories";
import { formatDate, formatDateTime, formatQuantity } from "@/lib/format";

const PAPER_WIDTH = 794;

const PRINT_CSS = `
@page { size: A4 portrait; margin: 0; }
#print-root { display: none; }
@media print {
  html, body { margin: 0 !important; padding: 0 !important; background: #fff !important; height: auto !important; overflow: visible !important; }
  body > *:not(#print-root) { display: none !important; }
  #print-root { display: block !important; }
  #print-root, #print-root * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  #print-root tr { break-inside: avoid; }
}
`;

const SYSTEM_OPTIONS = [
  { value: "hidden", label: "Sans le théorique" },
  { value: "shown", label: "Avec le théorique" },
] as const;

type SystemOption = (typeof SYSTEM_OPTIONS)[number]["value"];

type PaperProps = {
  inventory: StockInventory;
  company: string;
  mode: "count" | "report";
  showSystem: boolean;
};

function SheetPaper({ inventory, company, mode, showSystem }: PaperProps) {
  const lines = inventory.lines ?? [];
  const report = mode === "report";

  return (
    <div style={{ width: "210mm" }} className="bg-white text-[9.5pt] leading-normal text-[#0f172a]">
      <table className="w-full border-collapse">
        <thead>
          <tr>
            <td>
              <div className="h-[12mm]" />
            </td>
          </tr>
        </thead>

        <tbody>
          <tr>
            <td className="px-[12mm] align-top">
              <header className="flex items-start justify-between gap-6 border-b-2 border-[#0f172a] pb-4">
                <div>
                  <p className="font-display text-[17pt] font-semibold leading-none tracking-heading">{company}</p>
                  <p className="mt-2 text-[9pt] text-[#64748b]">
                    {report ? "Compte rendu d'inventaire" : "Feuille de comptage"}
                  </p>
                </div>

                <div className="text-right">
                  <p className="text-[7.5pt] font-medium uppercase tracking-[0.12em] text-[#64748b]">Inventaire</p>
                  <p className="mt-1 text-[14pt] font-semibold tabular-nums">{inventory.number ?? "En cours"}</p>
                </div>
              </header>

              <dl className="mt-4 grid grid-cols-4 gap-4 text-[9pt]">
                <div>
                  <dt className="text-[7.5pt] font-medium uppercase tracking-[0.1em] text-[#64748b]">Entrepôt</dt>
                  <dd className="mt-0.5 font-medium">{inventory.warehouse.name}</dd>
                </div>
                <div>
                  <dt className="text-[7.5pt] font-medium uppercase tracking-[0.1em] text-[#64748b]">Portée</dt>
                  <dd className="mt-0.5 font-medium">{scopeLabel(inventory)}</dd>
                </div>
                <div>
                  <dt className="text-[7.5pt] font-medium uppercase tracking-[0.1em] text-[#64748b]">Ouvert le</dt>
                  <dd className="mt-0.5 font-medium">
                    {inventory.created_at ? formatDateTime(inventory.created_at) : "—"}
                  </dd>
                </div>
                <div>
                  <dt className="text-[7.5pt] font-medium uppercase tracking-[0.1em] text-[#64748b]">
                    {report ? "Validé le" : "Compté par"}
                  </dt>
                  <dd className="mt-0.5 font-medium">
                    {report ? (inventory.validated_at ? formatDateTime(inventory.validated_at) : "—") : "\u00a0"}
                  </dd>
                </div>
              </dl>

              <table className="mt-5 w-full border-collapse text-[9pt]">
                <thead>
                  <tr className="bg-[#f1f5f9] text-left text-[7.5pt] font-semibold uppercase tracking-[0.08em] text-[#475569]">
                    <th className="px-2 py-2">Article</th>
                    <th className="px-2 py-2">Unité</th>
                    {showSystem || report ? <th className="px-2 py-2 text-right">Théorique</th> : null}
                    <th className="px-2 py-2 text-right">Compté</th>
                    {report ? <th className="px-2 py-2 text-right">Écart</th> : null}
                    <th className="px-2 py-2">Observations</th>
                  </tr>
                </thead>

                <tbody>
                  {lines.map((line) => (
                    <tr key={line.id} className="border-b border-[#e2e8f0] align-middle">
                      <td className="px-2 py-2">
                        <p className="font-medium">{line.article.name}</p>
                        <p className="text-[7.5pt] text-[#64748b]">{line.article.code}</p>
                      </td>
                      <td className="px-2 py-2 text-[#475569]">{line.article.unit.symbol}</td>
                      {showSystem || report ? (
                        <td className="px-2 py-2 text-right tabular-nums text-[#475569]">
                          {line.system_quantity !== undefined ? formatQuantity(line.system_quantity) : "—"}
                        </td>
                      ) : null}
                      <td className="w-[28mm] px-2 py-2 text-right tabular-nums">
                        {line.counted_quantity !== null ? (
                          <span className="font-medium">{formatQuantity(line.counted_quantity)}</span>
                        ) : report ? (
                          <span className="text-[#94a3b8]">Non compté</span>
                        ) : (
                          <span className="inline-block h-[7mm] w-full border-b border-[#94a3b8]" />
                        )}
                      </td>
                      {report ? (
                        <td className="px-2 py-2 text-right font-medium tabular-nums">
                          {line.counted_quantity !== null && line.variance != null ? signedQuantity(line.variance) : "—"}
                        </td>
                      ) : null}
                      <td className="w-[40mm] px-2 py-2 text-[8pt] text-[#475569]">
                        {report ? (
                          <>
                            {line.note ?? ""}
                            {line.expiry_date ? ` · exp. ${formatDate(line.expiry_date)}` : ""}
                          </>
                        ) : (
                          <span className="inline-block h-[7mm] w-full border-b border-[#cbd5e1]" />
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>

              <footer className="mt-8 flex justify-between gap-8 break-inside-avoid text-[8.5pt] text-[#64748b]">
                <div className="w-1/2">
                  <p>Compté par :</p>
                  <div className="mt-6 border-b border-[#94a3b8]" />
                </div>
                <div className="w-1/2">
                  <p>Contrôlé par :</p>
                  <div className="mt-6 border-b border-[#94a3b8]" />
                </div>
              </footer>

              <p className="mt-6 text-[7.5pt] text-[#94a3b8]">
                {lines.length} article{lines.length > 1 ? "s" : ""} · imprimé le {formatDateTime(new Date().toISOString())}
              </p>
            </td>
          </tr>
        </tbody>

        <tfoot>
          <tr>
            <td>
              <div className="h-[12mm]" />
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  );
}

/** Adapte la feuille à la largeur disponible (utile sur mobile), sans jamais l'agrandir. */
function useFitScale(naturalWidth: number) {
  const containerRef = useRef<HTMLDivElement>(null);
  const paperRef = useRef<HTMLDivElement>(null);
  const [scale, setScale] = useState(1);
  const [height, setHeight] = useState(0);

  useEffect(() => {
    const container = containerRef.current;
    const paper = paperRef.current;

    if (!container || !paper) return;

    const update = () => {
      setScale(Math.min(1, container.clientWidth / naturalWidth));
      setHeight(paper.offsetHeight);
    };

    update();

    const observer = new ResizeObserver(update);
    observer.observe(container);
    observer.observe(paper);

    return () => observer.disconnect();
  }, [naturalWidth]);

  return { containerRef, paperRef, scale, height };
}

function PrintPortal({ children }: { children: ReactNode }) {
  return createPortal(<div id="print-root">{children}</div>, document.body);
}

function SheetView({ inventory, company }: { inventory: StockInventory; company: string }) {
  const report = inventory.status !== "counting";
  const canShowSystem = inventory.lines?.some((line) => line.system_quantity !== undefined) ?? false;

  const [system, setSystem] = useState<SystemOption>(inventory.blind ? "hidden" : "shown");
  const showSystem = canShowSystem && system === "shown";
  const mode = report ? "report" : "count";

  const { containerRef, paperRef, scale, height } = useFitScale(PAPER_WIDTH);

  return (
    <div className="mx-auto max-w-5xl space-y-6">
      <style>{PRINT_CSS}</style>

      <Link
        href={`/stock-inventories/${inventory.id}`}
        className="inline-flex items-center gap-2 text-sm text-muted-foreground transition-colors duration-200 ease-smooth hover:text-foreground"
      >
        <ArrowLeft className="size-4" strokeWidth={1.5} aria-hidden />
        Retour à l&apos;inventaire
      </Link>

      <header className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="space-y-1">
          <h1 className="text-3xl">{report ? "Compte rendu" : "Feuille de comptage"}</h1>
          <p className="text-sm text-muted-foreground">
            Pour enregistrer en PDF, choisissez « Enregistrer au format PDF » dans la fenêtre d&apos;impression.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          {!report && canShowSystem ? (
            <SegmentedControl
              label="Stock théorique sur la feuille"
              options={SYSTEM_OPTIONS}
              value={system}
              onChange={setSystem}
            />
          ) : null}

          <Button onClick={() => window.print()}>
            <Printer strokeWidth={1.5} aria-hidden />
            Imprimer
          </Button>
        </div>
      </header>

      {!report && inventory.blind ? (
        <Alert variant="info" title="Comptage à l'aveugle">
          Les quantités du système sont cachées pendant le comptage : la feuille s&apos;imprime sans le théorique.
        </Alert>
      ) : null}

      <div className="rounded-xl bg-muted p-3 sm:p-6">
        <div ref={containerRef}>
          <div className="mx-auto" style={{ width: PAPER_WIDTH * scale, height: height * scale }}>
            <div
              ref={paperRef}
              className="bg-white shadow-popover"
              style={{ width: PAPER_WIDTH, transform: `scale(${scale})`, transformOrigin: "top left" }}
            >
              <SheetPaper inventory={inventory} company={company} mode={mode} showSystem={showSystem} />
            </div>
          </div>
        </div>
      </div>

      <PrintPortal>
        <SheetPaper inventory={inventory} company={company} mode={mode} showSystem={showSystem} />
      </PrintPortal>
    </div>
  );
}

export function InventorySheet({ id }: { id: string }) {
  const { tenant } = useActiveMembership();
  const query = useStockInventory(id);
  const profile = useCompanyProfile();

  if (query.isPending) {
    return <Skeleton className="mx-auto h-[32rem] w-full max-w-3xl rounded-xl" />;
  }

  if (query.isError) {
    const notFound = query.error instanceof ApiError && query.error.status === 404;

    return notFound ? (
      <EmptyState
        icon={ClipboardCheck}
        title="Inventaire introuvable"
        description="Cet inventaire n'existe pas."
        action={
          <Link href="/stock-inventories" className={buttonVariants({ variant: "secondary" })}>
            Retour aux inventaires
          </Link>
        }
      />
    ) : (
      <Alert variant="danger" title="Impossible de charger la feuille">
        {query.error instanceof ApiError ? query.error.message : "Une erreur inattendue est survenue. Réessayez."}
      </Alert>
    );
  }

  return <SheetView key={query.data.id} inventory={query.data} company={profile.data?.name ?? tenant.name} />;
}