"use client";

import { Plus, X } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState, type FormEvent } from "react";
import { toast } from "sonner";
import { useActiveMembership } from "@/components/session/session-provider";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { FormSection } from "@/components/ui/form-section";
import { RemoteCombobox } from "@/components/ui/remote-combobox";
import { SegmentedControl } from "@/components/ui/segmented-control";
import { Select } from "@/components/ui/select";
import { Skeleton } from "@/components/ui/skeleton";
import { Textarea } from "@/components/ui/textarea";
import { useCategoryOptions, useStockInventoryMutations } from "@/hooks/use-stock-inventories";
import { useWarehouses } from "@/hooks/use-warehouses";
import { listArticles, type Article } from "@/lib/api/articles";
import { ApiError } from "@/lib/api/client";
import type { InventoryScope, StockInventoryInput } from "@/lib/api/stock-inventories";
import { pickFieldMessages } from "@/lib/forms";

const FIELDS = ["warehouse_id", "scope", "category_id", "article_ids", "notes"] as const;

type FieldName = (typeof FIELDS)[number];
type FieldMessages = Partial<Record<FieldName, string>>;

const SCOPES = [
  { value: "all", label: "Tout le stock" },
  { value: "category", label: "Une catégorie" },
  { value: "selection", label: "Des articles" },
] as const;

const VISIBILITY = [
  { value: "visible", label: "Stock théorique visible" },
  { value: "blind", label: "À l'aveugle" },
] as const;

type Visibility = (typeof VISIBILITY)[number]["value"];

export function InventoryForm() {
  const router = useRouter();
  const { tenant, abilities } = useActiveMembership();
  const mutations = useStockInventoryMutations();
  const warehouses = useWarehouses({ search: "", status: "all" });

  const [warehouseId, setWarehouseId] = useState<string | null>(null);
  const [scope, setScope] = useState<InventoryScope>("all");
  const [categoryId, setCategoryId] = useState("");
  const [picked, setPicked] = useState<Article[]>([]);
  const [visibility, setVisibility] = useState<Visibility>("visible");
  const [notes, setNotes] = useState("");
  const [messages, setMessages] = useState<FieldMessages>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const categories = useCategoryOptions(scope === "category");

  if (!abilities.manage_stock) {
    return (
      <Alert variant="danger" title="Accès réservé">
        Seuls le propriétaire, les administrateurs et les gestionnaires de stock peuvent gérer les inventaires.
      </Alert>
    );
  }

  if (warehouses.isPending) {
    return (
      <div className="space-y-6">
        <Skeleton className="h-48 w-full rounded-xl" />
        <Skeleton className="h-48 w-full rounded-xl" />
      </div>
    );
  }

  if (warehouses.isError) {
    return (
      <Alert variant="danger" title="Impossible de préparer le formulaire">
        Impossible de charger les entrepôts. Rechargez la page, puis réessayez.
      </Alert>
    );
  }

  const active = warehouses.data.data.filter((item) => item.is_active);
  const main = active.find((item) => item.is_main);
  const effectiveWarehouseId = warehouseId ?? main?.id ?? active[0]?.id ?? "";

  function clearMessage(field: FieldName) {
    setMessages((previous) => ({ ...previous, [field]: undefined }));
  }

  function addArticle(article: Article) {
    setPicked((current) => (current.some((item) => item.id === article.id) ? current : [...current, article]));
    clearMessage("article_ids");
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    if (submitting) return;

    setSubmitting(true);
    setFormError(null);
    setMessages({});

    const input: StockInventoryInput = {
      warehouse_id: effectiveWarehouseId,
      scope,
      category_id: scope === "category" && categoryId !== "" ? categoryId : null,
      article_ids: scope === "selection" ? picked.map((item) => item.id) : null,
      blind: visibility === "blind",
      notes: notes.trim() === "" ? null : notes,
    };

    try {
      const created = await mutations.create.mutateAsync(input);

      toast.success("Inventaire ouvert : vous pouvez commencer à compter.");
      router.push(`/stock-inventories/${created.id}`);
    } catch (error) {
      if (error instanceof ApiError && error.code === "validation_error") {
        const fieldMessages = pickFieldMessages(error.fieldErrors, FIELDS);

        if (Object.keys(fieldMessages).length > 0) {
          setMessages(fieldMessages);
          setSubmitting(false);
          return;
        }
      }

      setFormError(error instanceof ApiError ? error.message : "Une erreur inattendue est survenue. Réessayez.");
      setSubmitting(false);
    }
  }

  return (
    <form noValidate onSubmit={handleSubmit} aria-busy={submitting || undefined} className="space-y-6">
      <FormSection title="Entrepôt" description="Un seul inventaire peut être ouvert à la fois par entrepôt.">
        <Field label="Entrepôt à inventorier" error={messages.warehouse_id}>
          <Select
            size="lg"
            options={active.map((item) => ({ value: item.id, label: item.name }))}
            value={effectiveWarehouseId}
            onValueChange={(value) => {
              setWarehouseId(value);
              clearMessage("warehouse_id");
            }}
            placeholder="Choisir un entrepôt"
          />
        </Field>
      </FormSection>

      <FormSection
        title="Ce que vous comptez"
        description="Seuls les articles qui ont du stock dans l'entrepôt sont ajoutés. Vous pourrez en ajouter d'autres pendant le comptage."
      >
        <SegmentedControl
          label="Portée de l'inventaire"
          options={SCOPES}
          value={scope}
          onChange={(value) => {
            setScope(value);
            setMessages((previous) => ({ ...previous, category_id: undefined, article_ids: undefined }));
          }}
        />

        {scope === "category" ? (
          <Field
            label="Catégorie"
            error={messages.category_id}
            hint="Les articles directement rattachés à cette catégorie, sans ses sous-catégories."
          >
            <Select
              size="lg"
              options={(categories.data ?? []).map((item) => ({ value: item.id, label: item.label }))}
              value={categoryId}
              onValueChange={(value) => {
                setCategoryId(value);
                clearMessage("category_id");
              }}
              placeholder={categories.isPending ? "Chargement…" : "Choisir une catégorie"}
            />
          </Field>
        ) : null}

        {scope === "selection" ? (
          <div className="space-y-3">
            <Field label="Ajouter un article" error={messages.article_ids}>
              <RemoteCombobox<Article>
                size="lg"
                queryKey={["inventory-articles", tenant.id]}
                fetcher={(term, signal) =>
                  listArticles({ search: term, status: "active", categoryId: null, page: 1 }, signal).then(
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
                onChange={addArticle}
                placeholder="Rechercher un article"
                searchPlaceholder="Nom, code ou code-barres"
                emptyMessage="Aucun article ne correspond."
              />
            </Field>

            {picked.length > 0 ? (
              <ul className="divide-y rounded-lg border bg-background">
                {picked.map((item) => (
                  <li key={item.id} className="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                    <div className="min-w-0">
                      <p className="truncate font-medium text-foreground">{item.name}</p>
                      <p className="text-xs text-muted-foreground">{item.code}</p>
                    </div>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="size-8 shrink-0 px-0"
                      aria-label={`Retirer ${item.name}`}
                      onClick={() => setPicked((current) => current.filter((entry) => entry.id !== item.id))}
                    >
                      <X className="size-4" strokeWidth={1.5} aria-hidden />
                    </Button>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-sm text-muted-foreground">Aucun article choisi pour l&apos;instant.</p>
            )}
          </div>
        ) : null}
      </FormSection>

      <FormSection title="Mode de comptage">
        <SegmentedControl
          label="Visibilité du stock théorique"
          options={VISIBILITY}
          value={visibility}
          onChange={setVisibility}
        />

        <p className="text-sm text-muted-foreground">
          {visibility === "blind"
            ? "Celui qui compte ne voit pas les quantités du système : c'est la meilleure façon d'éviter qu'il recopie le chiffre attendu. Les écarts n'apparaissent qu'à la revue."
            : "Les quantités du système sont affichées à côté de chaque article, avec l'écart en direct pendant la saisie."}
        </p>
      </FormSection>

      <FormSection title="Notes">
        <Field label="Notes" optional error={messages.notes}>
          <Textarea
            placeholder="Inventaire de fin de mois, contrôle après livraison…"
            value={notes}
            onChange={(event) => {
              setNotes(event.target.value);
              clearMessage("notes");
            }}
          />
        </Field>
      </FormSection>

      {formError ? (
        <Alert variant="danger" title="Ouverture impossible">
          {formError}
        </Alert>
      ) : null}

      <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
        <Button
          type="button"
          variant="ghost"
          size="lg"
          disabled={submitting}
          onClick={() => router.push("/stock-inventories")}
        >
          Annuler
        </Button>
        <Button type="submit" size="lg" loading={submitting}>
          <Plus strokeWidth={1.5} aria-hidden />
          Ouvrir l&apos;inventaire
        </Button>
      </div>
    </form>
  );
}