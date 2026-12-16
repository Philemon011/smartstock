"use client";

import * as AlertDialogPrimitive from "@radix-ui/react-alert-dialog";
import { Check, Copy, Printer, TriangleAlert } from "lucide-react";
import { useState } from "react";
import { createPortal } from "react-dom";
import { useActiveMembership } from "@/components/session/session-provider";
import { Button } from "@/components/ui/button";
import type { Credentials } from "@/lib/api/team";

export type CredentialsView = {
  name: string;
  credentials: Credentials;
  kind: "created" | "reset";
};

const PRINT_CSS = `
@page { margin: 18mm; }
#print-root { display: none; }
@media print {
  html, body { margin: 0 !important; padding: 0 !important; background: #fff !important; height: auto !important; overflow: visible !important; }
  body > *:not(#print-root) { display: none !important; }
  #print-root { display: block !important; }
}
`;

async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);

    return true;
  } catch {
    return false;
  }
}

function CopyField({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState<"yes" | "no" | null>(null);

  async function copy() {
    const ok = await copyText(value);

    setCopied(ok ? "yes" : "no");
    window.setTimeout(() => setCopied(null), 2000);
  }

  return (
    <div className="space-y-1.5">
      <p className="text-sm text-muted-foreground">{label}</p>
      <div className="flex items-center gap-2">
        <code className="min-w-0 flex-1 select-all break-all rounded-md border bg-background px-3 py-2.5 font-mono text-sm text-foreground">
          {value}
        </code>
        <Button type="button" variant="secondary" size="sm" className="shrink-0" onClick={() => void copy()}>
          {copied === "yes" ? (
            <Check strokeWidth={1.5} aria-hidden />
          ) : (
            <Copy strokeWidth={1.5} aria-hidden />
          )}
          {copied === "yes" ? "Copié" : copied === "no" ? "Copie impossible" : "Copier"}
        </Button>
      </div>
    </div>
  );
}

function AccessCard({ view, company }: { view: CredentialsView; company: string }) {
  const origin = typeof window === "undefined" ? "" : window.location.origin;

  return (
    <div style={{ fontFamily: "system-ui, sans-serif", color: "#0f172a", maxWidth: "120mm" }}>
      <div style={{ border: "2px solid #0f172a", borderRadius: "8px", padding: "10mm" }}>
        <p style={{ fontSize: "9pt", letterSpacing: "0.12em", textTransform: "uppercase", color: "#64748b", margin: 0 }}>
          Accès à votre espace
        </p>
        <p style={{ fontSize: "18pt", fontWeight: 600, margin: "2mm 0 6mm" }}>{company}</p>

        <p style={{ fontSize: "10pt", margin: "0 0 5mm" }}>{view.name}</p>

        <p style={{ fontSize: "8pt", textTransform: "uppercase", letterSpacing: "0.1em", color: "#64748b", margin: 0 }}>
          Identifiant
        </p>
        <p style={{ fontFamily: "monospace", fontSize: "12pt", margin: "1mm 0 5mm", wordBreak: "break-all" }}>
          {view.credentials.login}
        </p>

        <p style={{ fontSize: "8pt", textTransform: "uppercase", letterSpacing: "0.1em", color: "#64748b", margin: 0 }}>
          Mot de passe provisoire
        </p>
        <p style={{ fontFamily: "monospace", fontSize: "15pt", fontWeight: 600, margin: "1mm 0 6mm" }}>
          {view.credentials.password}
        </p>

        <p style={{ fontSize: "9pt", color: "#475569", margin: 0 }}>
          Connectez-vous sur {origin}/login. Vous devrez choisir votre propre mot de passe dès la première connexion.
        </p>
      </div>

      <p style={{ fontSize: "8pt", color: "#94a3b8", marginTop: "4mm" }}>
        Document confidentiel : remettez-le en main propre, puis détruisez-le.
      </p>
    </div>
  );
}

type CredentialsDialogProps = {
  view: CredentialsView | null;
  onClose: () => void;
};

export function CredentialsDialog({ view, onClose }: CredentialsDialogProps) {
  const { tenant } = useActiveMembership();

  return (
    <AlertDialogPrimitive.Root open={view !== null}>
      <AlertDialogPrimitive.Portal>
        <AlertDialogPrimitive.Overlay className="fixed inset-0 z-50 bg-foreground/30 data-[state=closed]:animate-fade-out data-[state=open]:animate-fade-in" />

        <AlertDialogPrimitive.Content
          // Aucune fermeture accidentelle : ces informations ne seront plus jamais affichées.
          onEscapeKeyDown={(event) => event.preventDefault()}
          className="fixed inset-0 z-50 m-auto h-fit max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-lg overflow-y-auto rounded-xl border bg-card p-6 shadow-popover outline-none data-[state=open]:animate-pop-in"
        >
          <AlertDialogPrimitive.Title className="font-display text-lg font-semibold tracking-heading">
            {view?.kind === "reset" ? "Nouveau mot de passe provisoire" : "Compte créé"}
          </AlertDialogPrimitive.Title>
          <AlertDialogPrimitive.Description className="mt-2 text-sm text-muted-foreground">
            {view
              ? `Voici les informations de connexion de ${view.name}. Remettez-les-lui : elle devra choisir son propre mot de passe dès sa première connexion.`
              : ""}
          </AlertDialogPrimitive.Description>

          {view ? (
            <div className="mt-5 space-y-4">
              <div className="flex gap-3 rounded-lg bg-warning-soft p-3 text-sm text-warning">
                <TriangleAlert className="mt-0.5 size-4 shrink-0" strokeWidth={1.5} aria-hidden />
                <p>
                  Ces informations ne seront <strong>plus jamais affichées</strong>. Copiez-les ou imprimez la carte
                  d&apos;accès avant de fermer cette fenêtre. En cas de perte, vous pourrez réinitialiser le mot de
                  passe.
                </p>
              </div>

              <CopyField label="Identifiant de connexion" value={view.credentials.login} />
              <CopyField label="Mot de passe provisoire" value={view.credentials.password} />

              <p className="text-xs text-muted-foreground">
                Cet identifiant ressemble à une adresse email mais ne reçoit jamais de courrier : il ne sert qu&apos;à se
                connecter.
              </p>
            </div>
          ) : null}

          <div className="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <Button type="button" variant="secondary" onClick={() => window.print()}>
              <Printer strokeWidth={1.5} aria-hidden />
              Imprimer la carte d&apos;accès
            </Button>
            <Button type="button" onClick={onClose}>
              J&apos;ai noté ces informations
            </Button>
          </div>
        </AlertDialogPrimitive.Content>
      </AlertDialogPrimitive.Portal>

      {view
        ? createPortal(
            <>
              <style>{PRINT_CSS}</style>
              <div id="print-root">
                <AccessCard view={view} company={tenant.name} />
              </div>
            </>,
            document.body,
          )
        : null}
    </AlertDialogPrimitive.Root>
  );
}