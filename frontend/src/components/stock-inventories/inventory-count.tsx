"use client";

import { Check, ChevronDown, Printer, Trash2 } from "lucide-react";
import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { toast } from "sonner";
import {
  InventoryProgress,
  isNonZero,
  searchKey,
  signedQuantity,
  varianceTone,
} from "@/components/stock-inventories/inventory-meta";
import { useActiveMembership } from "@/components/session/session-provider";
import { AffixInput } from "@/components/ui/affix-input";
import { Alert } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/confirm-dialog";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { RemoteCombobox } from "@/components/ui/remote-combobox";
import { SearchInput } from "@/components/ui/search-input";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { useStockInventoryMutations } from "@/hooks/use-stock-inventories";
import { listArticles, type Article } from "@/lib/api/articles";
import { ApiError } from "@/lib/api/client";
import type { InventoryCountInput, InventoryLine, StockInventory } from "@/lib/api/stock-inventories";
import { decimalToString, parseDecimal } from "@/lib/decimal";
import { formatQuantity } from "@/lib/format";
import { compare, normalizeNumber, subtract } from "@/lib/sale-math";
import { cn } from "@/lib/utils";

type Edit = { counted: string; note: string; expiry: string };
type LineMessages = Partial<Record<"counted" | "note" | "expiry", string>>;
type SaveState = "idle" | "saving" | "saved" | "error";

const AUTOSAVE_DELAY_MS = 800;

const FILTERS = [
  { value: "all", label: "Tous" },
  { value: "todo", label: "Non comptés" },
] as const;

type Filter = (typeof FILTERS)[number]["value"];

const emptyToNull = (value: string): string | null => (value.trim() === "" ? null : value);

function baseEdit(line: InventoryLine): Edit {
  return {
    counted: line.counted_quantity ?? "",
    note: line.note ?? "",
    expiry: line.expiry_date ?? "",
  };
}

function sameEdit(a: Edit, b: Edit): boolean {
  return (
    normalizeNumber(a.counted) === normalizeNumber(b.counted) &&
    a.note.trim() === b.note.trim() &&
    a.expiry === b.expiry
  );
}

function isCounted(edit: Edit): boolean {
  return parseDecimal(edit.counted) !== null;
}

function checkQuantity(value: string, allowsDecimals: boolean): string | null {
  const text = value.trim().replace(",", ".");

  if (text === "") return null;

  if (!/^\d{1,12}(\.\d{1,3})?$/.test(text)) {
    return "Quantité invalide : des chiffres, avec 3 décimales au plus.";
  }

  if (!allowsDecimals && /\.\d*[1-9]/.test(text)) {
    return "Cette unité n'accepte pas les décimales.";
  }

  return null;
}

/** Écart en direct : compté − théorique, sous la forme brute « -5 », « 3 » ou « 0 ». */
function liveVariance(line: InventoryLine, counted: string): string | null {
  if (line.system_quantity === undefined) return null;

  const countedValue = parseDecimal(counted);
  const system = parseDecimal(line.system_quantity);

  if (!countedValue || !system) return null;

  const order = compare(countedValue, system);

  if (order === 0) return "0";

  return order > 0
    ? decimalToString(subtract(countedValue, system), true)
    : `-${decimalToString(subtract(system, countedValue), true)}`;
}

type CountRowProps = {
  line: InventoryLine;
  edit: Edit;
  messages: LineMessages;
  onChange: (patch: Partial<Edit>) => void;
  onRemove: () => void;
};

function CountRow({ line, edit, messages, onChange, onRemove }: CountRowProps) {
  const article = line.article;
  const counted = isCounted(edit);
  const variance = liveVariance(line, edit.counted);
  const surplusNeedsExpiry = article.track_expiry && variance !== null && isNonZero(variance) && !variance.startsWith("-");
  const hasDetails = edit.note.trim() !== "" || edit.expiry !== "" || surplusNeedsExpiry;
  const [open, setOpen] = useState(hasDetails);
  const showDetails = open || hasDetails || messages.note !== undefined || messages.expiry !== undefined;

  return (
    <li className="rounded-xl border bg-card p-4 shadow-card sm:p-5">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0 space-y-1">
          <p className="flex items-center gap-2 font-medium text-foreground">
            <span className="break-words">{article.name}</span>
            {counted && !messages.counted ? (
              <Check className="size-4 shrink-0 text-success" strokeWidth={2} aria-label="Compté" />
            ) : null}
          </p>
          <p className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
            {article.code}
            {line.is_manual ? <Badge>Ajouté</Badge> : null}
          </p>

          {line.system_quantity !== undefined ? (
            <p className="pt-1 text-sm text-muted-foreground">
              Théorique :{" "}
              <span className="font-medium tabular-nums text-foreground">
                {formatQuantity(line.system_quantity)} {article.unit.symbol}
              </span>
            </p>
          ) : null}
        </div>

        <div className="sm:w-60 sm:shrink-0">
          <AffixInput
            size="lg"
            inputMode="decimal"
            autoComplete="off"
            placeholder="Quantité comptée"
            aria-label={`Quantité comptée de ${article.name}`}
            aria-invalid={messages.counted ? true : undefined}
            suffix={article.unit.symbol}
            value={edit.counted}
            onChange={(event) => onChange({ counted: event.target.value })}
          />

          {messages.counted ? <p className="mt-1.5 text-sm text-danger">{messages.counted}</p> : null}

          {variance !== null && !messages.counted ? (
            <p className={cn("mt-1.5 text-sm tabular-nums", varianceTone(variance))}>
              Écart : {signedQuantity(variance)} {article.unit.symbol}
            </p>
          ) : null}
        </div>
      </div>

      <div className="mt-3 flex items-center justify-between gap-3">
        <button
          type="button"
          onClick={() => setOpen((current) => !current)}
          aria-expanded={showDetails}
          className="inline-flex items-center gap-1.5 rounded-sm text-sm font-medium text-primary outline-none transition-colors duration-200 ease-smooth hover:underline focus-visible:ring-4 focus-visible:ring-ring/15"
        >
          <ChevronDown
            className={cn("size-4 transition-transform duration-200 ease-smooth", showDetails && "rotate-180")}
            strokeWidth={1.5}
            aria-hidden
          />
          {article.track_expiry ? "Note et date d'expiration" : "Ajouter une note"}
        </button>

        {line.is_manual ? (
          <Button
            type="button"
            variant="ghost"
            size="sm"
            aria-label={`Retirer ${article.name} de l'inventaire`}
            onClick={onRemove}
          >
            <Trash2 className="size-4" strokeWidth={1.5} aria-hidden />
            Retirer
          </Button>
        ) : null}
      </div>

      {showDetails ? (
        <div className="mt-4 grid gap-4 sm:grid-cols-2">
          <Field label="Note" optional error={messages.note}>
            <Input
              size="lg"
              autoComplete="off"
              placeholder="Casse, erreur de rangement…"
              value={edit.note}
              onChange={(event) => onChange({ note: event.target.value })}
            />
          </Field>

          {article.track_expiry ? (
            <Field
              label="Date d'expiration"
              optional={!surplusNeedsExpiry}
              error={messages.expiry}
              hint={
                surplusNeedsExpiry
                  ? "Obligatoire : il y a un excédent, il faut dater le stock en plus."
                  : "Seulement utile s'il y a un excédent à dater."
              }
            >
              <Input
                size="lg"
                type="date"
                value={edit.expiry}
                onChange={(event) => onChange({ expiry: event.target.value })}
              />
            </Field>
          ) : null}
        </div>
      ) : null}
    </li>
  );
}

const SAVE_LABELS: Record<SaveState, string> = {
  idle: "",
  saving: "Enregistrement…",
  saved: "Enregistré",
  error: "Non enregistré",
};

export function InventoryCount({ inventory }: { inventory: StockInventory }) {
  const { tenant } = useActiveMembership();
  const mutations = useStockInventoryMutations();

  const lines = useMemo(() => inventory.lines ?? [], [inventory.lines]);

  const [edits, setEdits] = useState<Record<string, Edit>>({});
  const [messages, setMessages] = useState<Record<string, LineMessages>>({});
  const [saveState, setSaveState] = useState<SaveState>("idle");
  const [saveError, setSaveError] = useState<string | null>(null);
  const [search, setSearch] = useState("");
  const [filter, setFilter] = useState<Filter>("all");
  const [todoIds, setTodoIds] = useState<Set<string> | null>(null);
  const [finishOpen, setFinishOpen] = useState(false);
  const [finishError, setFinishError] = useState<string | null>(null);
  const [finishing, setFinishing] = useState(false);

  const inventoryRef = useRef(inventory);
  const editsRef = useRef(edits);
  const queueRef = useRef<Promise<boolean>>(Promise.resolve(true));

  useEffect(() => {
    inventoryRef.current = inventory;
  }, [inventory]);

  useEffect(() => {
    editsRef.current = edits;
  }, [edits]);

  const effective = useCallback((line: InventoryLine): Edit => edits[line.id] ?? baseEdit(line), [edits]);

  const doSave = useCallback(async (): Promise<boolean> => {
    const current = editsRef.current;
    const lineById = new Map((inventoryRef.current.lines ?? []).map((line) => [line.id, line]));

    const payload: InventoryCountInput[] = [];
    const sent: { id: string; edit: Edit }[] = [];
    const invalid: Record<string, LineMessages> = {};

    for (const [id, edit] of Object.entries(current)) {
      const line = lineById.get(id);

      if (!line) continue;

      const problem = checkQuantity(edit.counted, line.article.unit.allows_decimals);

      if (problem) {
        invalid[id] = { counted: problem };
        continue;
      }

      payload.push({
        id,
        counted_quantity: edit.counted.trim() === "" ? null : normalizeNumber(edit.counted),
        note: emptyToNull(edit.note),
        expiry_date: line.article.track_expiry ? emptyToNull(edit.expiry) : null,
      });
      sent.push({ id, edit });
    }

    setMessages(invalid);

    const hasInvalid = Object.keys(invalid).length > 0;

    if (payload.length === 0) {
      setSaveState(hasInvalid ? "error" : "idle");
      setSaveError(hasInvalid ? "Corrigez les quantités signalées pour les enregistrer." : null);

      return !hasInvalid;
    }

    setSaveState("saving");
    setSaveError(null);

    try {
      await mutations.saveCounts.mutateAsync({ id: inventoryRef.current.id, lines: payload });

      // Une ligne modifiée pendant l'envoi reste en attente et sera enregistrée au prochain passage.
      setEdits((previous) => {
        const next = { ...previous };

        for (const { id, edit } of sent) {
          const now = next[id];

          if (now && sameEdit(now, edit)) delete next[id];
        }

        return next;
      });

      setSaveState(hasInvalid ? "error" : "saved");
      setSaveError(hasInvalid ? "Corrigez les quantités signalées pour les enregistrer." : null);

      return !hasInvalid;
    } catch (error) {
      if (error instanceof ApiError && error.code === "validation_error") {
        const fromServer: Record<string, LineMessages> = { ...invalid };

        for (const [key, list] of Object.entries(error.fieldErrors)) {
          const match = /^lines\.(\d+)\.(\w+)$/.exec(key);

          if (!match || !list[0]) continue;

          const target = payload[Number(match[1])];

          if (!target) continue;

          const field = match[2] === "counted_quantity" ? "counted" : match[2] === "expiry_date" ? "expiry" : "note";

          fromServer[target.id] = { ...fromServer[target.id], [field]: list[0] };
        }

        setMessages(fromServer);
      }

      setSaveState("error");
      setSaveError(
        error instanceof ApiError && error.code !== "validation_error"
          ? error.message
          : "Certaines quantités n'ont pas été enregistrées.",
      );

      return false;
    }
  }, [mutations.saveCounts]);

  const flush = useCallback((): Promise<boolean> => {
    queueRef.current = queueRef.current.then(doSave, doSave);

    return queueRef.current;
  }, [doSave]);

  // Enregistrement automatique : quelques instants après la dernière saisie.
  useEffect(() => {
    if (Object.keys(edits).length === 0) return;

    const timer = window.setTimeout(() => {
      void flush();
    }, AUTOSAVE_DELAY_MS);

    return () => window.clearTimeout(timer);
  }, [edits, flush]);

  // On ne laisse pas partir quelqu'un qui a des quantités non enregistrées.
  const dirty = Object.keys(edits).length > 0;

  useEffect(() => {
    if (!dirty) return;

    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault();
    };

    window.addEventListener("beforeunload", warn);

    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  function change(line: InventoryLine, patch: Partial<Edit>) {
    const base = baseEdit(line);
    const next = { ...(edits[line.id] ?? base), ...patch };

    setEdits((previous) => {
      const copy = { ...previous };

      if (sameEdit(next, base)) delete copy[line.id];
      else copy[line.id] = next;

      return copy;
    });

    setMessages((previous) => {
      if (!previous[line.id]) return previous;

      const copy = { ...previous };
      delete copy[line.id];

      return copy;
    });
  }

  async function removeLine(line: InventoryLine) {
    try {
      await mutations.removeLine.mutateAsync({ id: inventory.id, lineId: line.id });
      setEdits((previous) => {
        const copy = { ...previous };
        delete copy[line.id];

        return copy;
      });
      toast.success("Article retiré de l'inventaire.");
    } catch (error) {
      toast.error(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
    }
  }

  async function addArticle(article: Article) {
    try {
      await mutations.addLine.mutateAsync({ id: inventory.id, articleId: article.id });
      setFilter("all");
      setTodoIds(null);
      toast.success(`« ${article.name} » ajouté : saisissez la quantité comptée.`);
    } catch (error) {
      toast.error(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
    }
  }

  function changeFilter(value: Filter) {
    setFilter(value);
    // La liste « non comptés » est figée au moment du choix : une ligne ne disparaît pas sous les doigts pendant la saisie.
    setTodoIds(value === "todo" ? new Set(lines.filter((line) => !isCounted(effective(line))).map((line) => line.id)) : null);
  }

  const total = lines.length;
  const counted = lines.filter((line) => isCounted(effective(line))).length;
  const uncounted = total - counted;

  const term = searchKey(search.trim());
  const visible = lines.filter((line) => {
    if (term !== "" && !searchKey(`${line.article.name} ${line.article.code}`).includes(term)) return false;
    if (filter === "todo" && todoIds && !todoIds.has(line.id)) return false;

    return true;
  });

  async function confirmFinish() {
    setFinishError(null);
    setFinishing(true);

    try {
      const saved = await flush();

      if (!saved) {
        setFinishError("Certaines quantités ne sont pas enregistrées : corrigez celles qui sont signalées.");
        return;
      }

      await mutations.finish.mutateAsync(inventory.id);
      toast.success("Comptage terminé : vérifiez les écarts avant de valider.");
      setFinishOpen(false);
    } catch (error) {
      setFinishError(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
    } finally {
      setFinishing(false);
    }
  }

  return (
    <div className="space-y-6">
      {inventory.blind ? (
        <Alert variant="info" title="Comptage à l'aveugle">
          Les quantités du système sont cachées. Comptez ce que vous voyez : les écarts apparaîtront à la revue.
        </Alert>
      ) : null}

      <section className="space-y-4 rounded-xl border bg-card p-5 shadow-card">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
          <div className="sm:w-72">
            <InventoryProgress counted={counted} total={total} />
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <p
              role="status"
              aria-live="polite"
              className={cn(
                "text-sm",
                saveState === "error" ? "text-danger" : "text-muted-foreground",
              )}
            >
              {saveState === "idle" && dirty ? "Modifications en attente…" : SAVE_LABELS[saveState]}
            </p>

            <Link
              href={`/stock-inventories/${inventory.id}/sheet`}
              className={buttonVariants({ variant: "secondary", size: "sm" })}
            >
              <span className="inline-flex items-center gap-2">
                <Printer className="size-4" strokeWidth={1.5} aria-hidden />
                Feuille de comptage
              </span>
            </Link>
          </div>
        </div>

        {saveState === "error" && saveError ? (
          <div className="flex flex-col gap-3 rounded-lg bg-danger-soft p-3 text-sm text-danger sm:flex-row sm:items-center sm:justify-between">
            <p>{saveError}</p>
            <Button type="button" variant="secondary" size="sm" onClick={() => void flush()}>
              Réessayer
            </Button>
          </div>
        ) : null}

        <div className="grid gap-4 border-t pt-4 lg:grid-cols-2">
          <Field label="Ajouter un article trouvé sur place" hint="Un article que le système ne connaît pas dans cet entrepôt.">
            <RemoteCombobox<Article>
              size="lg"
              queryKey={["inventory-add-articles", tenant.id]}
              fetcher={(searchTerm, signal) =>
                listArticles({ search: searchTerm, status: "active", categoryId: null, page: 1 }, signal).then(
                  (result) => result.data,
                )
              }
              value={null}
              getKey={(item) => item.id}
              renderItem={(item) => (
                <span className="flex min-w-0 flex-col text-left">
                  <span className="truncate">{item.name}</span>
                  <span className="truncate text-xs text-muted-foreground">
                    {item.code} · {item.unit.symbol}
                  </span>
                </span>
              )}
              onChange={(item) => void addArticle(item)}
              placeholder="Rechercher un article"
              searchPlaceholder="Nom, code ou code-barres"
              emptyMessage="Aucun article ne correspond."
            />
          </Field>

          <div className="space-y-2">
            <p className="text-sm font-medium text-foreground">Retrouver une ligne</p>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
              <SearchInput
                size="lg"
                aria-label="Rechercher dans l'inventaire"
                placeholder="Nom ou code"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                className="sm:flex-1"
              />
              <SegmentedControl label="Filtrer les lignes" options={FILTERS} value={filter} onChange={changeFilter} />
            </div>
          </div>
        </div>
      </section>

      {visible.length === 0 ? (
        <p className="rounded-xl border bg-card p-6 text-center text-sm text-muted-foreground shadow-card">
          {term !== "" ? "Aucun article ne correspond à votre recherche." : "Rien à afficher."}
        </p>
      ) : (
        <ul className="space-y-3">
          {visible.map((line) => (
            <CountRow
              key={line.id}
              line={line}
              edit={effective(line)}
              messages={messages[line.id] ?? {}}
              onChange={(patch) => change(line, patch)}
              onRemove={() => void removeLine(line)}
            />
          ))}
        </ul>
      )}

      <div className="sticky bottom-0 z-10 -mx-4 border-t bg-card/95 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl sm:border sm:shadow-card">
        <div className="flex items-center justify-between gap-4">
          <p className="text-sm text-muted-foreground">
            <span className="font-medium tabular-nums text-foreground">{counted}</span> comptés sur {total}
            {uncounted > 0 ? <span className="hidden sm:inline"> · {uncounted} restent à compter</span> : null}
          </p>

          <Button
            size="lg"
            disabled={counted === 0}
            onClick={() => {
              setFinishError(null);
              setFinishOpen(true);
            }}
          >
            Terminer le comptage
          </Button>
        </div>
      </div>

      <ConfirmDialog
        open={finishOpen}
        onOpenChange={(open) => {
          if (!open && !finishing) setFinishOpen(false);
        }}
        title="Terminer le comptage ?"
        description="Les quantités du système et les écarts deviennent visibles pour la revue. Vous pourrez encore reprendre le comptage avant de valider : le stock n'est pas modifié à cette étape."
        confirmLabel="Terminer le comptage"
        pending={finishing}
        onConfirm={() => void confirmFinish()}
        error={finishError}
      >
        <dl className="space-y-2 rounded-lg bg-accent/60 p-4 text-sm">
          <div className="flex justify-between gap-4">
            <dt className="text-muted-foreground">Articles comptés</dt>
            <dd className="font-medium tabular-nums text-foreground">
              {counted} / {total}
            </dd>
          </div>
          <div className="flex justify-between gap-4">
            <dt className="text-muted-foreground">Non comptés (stock inchangé)</dt>
            <dd className="font-medium tabular-nums text-foreground">{uncounted}</dd>
          </div>
        </dl>
      </ConfirmDialog>
    </div>
  );
}