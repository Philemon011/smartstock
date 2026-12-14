<?php

namespace App\Services;

use App\Enums\InventoryStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Article;
use App\Models\StockInventory;
use App\Models\StockInventoryLine;
use App\Models\StockLot;
use App\Models\Warehouse;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockInventoryService
{
    private const MAX_LINES = 1000;

    public function __construct(
        private readonly SequenceGenerator $sequences,
        private readonly StockService $stock,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): StockInventory
    {
        return DB::transaction(function () use ($data): StockInventory {
            $this->lockTenant();

            $warehouse = Warehouse::query()->find($data['warehouse_id']);

            if ($warehouse === null || ! $warehouse->is_active) {
                throw new BusinessRuleException("Cet entrepôt n'est plus disponible. Choisissez-en un autre.", 'warehouse_inactive');
            }

            $open = StockInventory::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('status', '<>', 'validated')
                ->exists();

            if ($open) {
                throw new BusinessRuleException(
                    "Un inventaire est déjà en cours pour « {$warehouse->name} ». Terminez-le ou supprimez-le avant d'en ouvrir un autre.",
                    'inventory_already_open',
                );
            }

            $articleIds = $this->scopeArticles($data, $warehouse);

            if ($articleIds === []) {
                throw new BusinessRuleException(
                    'Aucun article en stock à compter dans cet entrepôt pour cette sélection.',
                    'inventory_empty',
                );
            }

            if (count($articleIds) > self::MAX_LINES) {
                throw new BusinessRuleException(
                    'Cet inventaire contient plus de '.self::MAX_LINES.' articles : choisissez une catégorie ou une sélection.',
                    'inventory_too_large',
                );
            }

            $inventory = (new StockInventory)->forceFill([
                'tenant_id' => app(CurrentTenant::class)->id(),
                'status' => InventoryStatus::Counting,
                'warehouse_id' => $warehouse->id,
                'scope' => $data['scope'],
                'category_id' => $data['scope'] === 'category' ? $data['category_id'] : null,
                'blind' => (bool) ($data['blind'] ?? false),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $inventory->save();

            $quantities = $this->systemQuantities($articleIds, $warehouse->id);

            foreach ($articleIds as $articleId) {
                (new StockInventoryLine)->forceFill([
                    'tenant_id' => $inventory->tenant_id,
                    'stock_inventory_id' => $inventory->id,
                    'article_id' => $articleId,
                    'is_manual' => false,
                    'system_quantity' => $quantities[$articleId] ?? '0.000',
                ])->save();
            }

            return $this->fresh($inventory);
        });
    }

    /**
     * Enregistre des quantités comptées. Le stock théorique est relevé à l'instant où chaque quantité change.
     *
     * @param  list<array<string, mixed>>  $inputs
     */
    public function saveCounts(StockInventory $inventory, array $inputs): StockInventory
    {
        return DB::transaction(function () use ($inventory, $inputs): StockInventory {
            $this->lockTenant();
            $inventory->refresh();
            $this->assertCounting($inventory);

            $lines = $inventory->lines()->with('article.unit')->get()->keyBy('id');
            $current = $this->systemQuantities($lines->pluck('article_id')->all(), $inventory->warehouse_id);

            foreach (array_values($inputs) as $index => $input) {
                $line = $lines->get($input['id']);

                if ($line === null) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.id" => "Cette ligne n'appartient pas à cet inventaire.",
                    ]);
                }

                $counted = $input['counted_quantity'] ?? null;
                $article = $line->article;

                if ($counted !== null) {
                    $fraction = rtrim(explode('.', $counted)[1] ?? '', '0');

                    if (! $article->unit->allows_decimals && $fraction !== '') {
                        $shown = rtrim(rtrim(bcadd($counted, '0', 3), '0'), '.');

                        throw ValidationException::withMessages([
                            "lines.{$index}.counted_quantity" => "Cette quantité représente {$shown} {$article->unit->symbol}, mais l'unité « {$article->unit->name} » n'accepte pas les décimales.",
                        ]);
                    }

                    $counted = bcadd($counted, '0', 3);
                }

                $attributes = [
                    'note' => $input['note'] ?? null,
                    'expiry_date' => $article->track_expiry ? ($input['expiry_date'] ?? null) : null,
                ];

                $previous = $line->counted_quantity !== null ? (string) $line->counted_quantity : null;
                $changed = $counted === null
                    ? $previous !== null
                    : ($previous === null || bccomp($previous, $counted, 3) !== 0);

                if ($changed) {
                    $attributes['counted_quantity'] = $counted;
                    $attributes['counted_at'] = $counted === null ? null : now();

                    if ($counted !== null) {
                        $attributes['system_quantity'] = $current[$line->article_id] ?? '0.000';
                    }
                }

                $line->forceFill($attributes)->save();
            }

            return $this->fresh($inventory);
        });
    }

    public function addLine(StockInventory $inventory, string $articleId): StockInventory
    {
        return DB::transaction(function () use ($inventory, $articleId): StockInventory {
            $this->lockTenant();
            $inventory->refresh();
            $this->assertCounting($inventory);

            $article = Article::query()->find($articleId);

            if ($article === null) {
                throw ValidationException::withMessages(['article_id' => 'Cet article est introuvable.']);
            }

            if (! $article->is_active) {
                throw new BusinessRuleException(
                    "L'article « {$article->name} » est désactivé : réactivez-le avant de le compter.",
                    'article_inactive',
                );
            }

            if ($inventory->lines()->where('article_id', $article->id)->exists()) {
                throw new BusinessRuleException(
                    "L'article « {$article->name} » est déjà dans cet inventaire.",
                    'article_already_in_inventory',
                );
            }

            $quantities = $this->systemQuantities([$article->id], $inventory->warehouse_id);

            (new StockInventoryLine)->forceFill([
                'tenant_id' => $inventory->tenant_id,
                'stock_inventory_id' => $inventory->id,
                'article_id' => $article->id,
                'is_manual' => true,
                'system_quantity' => $quantities[$article->id] ?? '0.000',
            ])->save();

            return $this->fresh($inventory);
        });
    }

    public function removeLine(StockInventory $inventory, StockInventoryLine $line): StockInventory
    {
        return DB::transaction(function () use ($inventory, $line): StockInventory {
            $this->lockTenant();
            $inventory->refresh();
            $this->assertCounting($inventory);

            if ($line->stock_inventory_id !== $inventory->id) {
                abort(404);
            }

            if (! $line->is_manual) {
                throw new BusinessRuleException(
                    'Seules les lignes ajoutées à la main peuvent être retirées.',
                    'line_not_removable',
                );
            }

            $line->delete();

            return $this->fresh($inventory);
        });
    }

    /**
     * Fin du comptage : les quantités théoriques et les écarts deviennent visibles pour la revue.
     */
    public function finish(StockInventory $inventory): StockInventory
    {
        return DB::transaction(function () use ($inventory): StockInventory {
            $this->lockTenant();
            $inventory->refresh();
            $this->assertCounting($inventory);

            $counted = $inventory->lines()->with('article')->whereNotNull('counted_quantity')->get();

            if ($counted->isEmpty()) {
                throw new BusinessRuleException(
                    'Comptez au moins un article avant de terminer le comptage.',
                    'inventory_nothing_counted',
                );
            }

            foreach ($counted as $line) {
                $this->assertExpiryProvided($line);
            }

            $inventory->forceFill(['status' => InventoryStatus::Review])->save();

            return $this->fresh($inventory);
        });
    }

    public function reopen(StockInventory $inventory): StockInventory
    {
        return DB::transaction(function () use ($inventory): StockInventory {
            $this->lockTenant();
            $inventory->refresh();

            if ($inventory->status !== InventoryStatus::Review) {
                throw new BusinessRuleException(
                    "Seul un inventaire à valider peut être rouvert pour recompter.",
                    'inventory_not_in_review',
                );
            }

            $inventory->forceFill(['status' => InventoryStatus::Counting])->save();

            return $this->fresh($inventory);
        });
    }

    /**
     * Corrige le stock : les manques sortent des lots (le lot qui expire en premier d'abord), les excédents créent un lot.
     */
    public function validate(StockInventory $inventory): StockInventory
    {
        return DB::transaction(function () use ($inventory): StockInventory {
            $this->lockTenant();
            $inventory->refresh();

            if ($inventory->status !== InventoryStatus::Review) {
                throw new BusinessRuleException(
                    "Terminez d'abord le comptage : seul un inventaire à valider peut être validé.",
                    'inventory_not_in_review',
                );
            }

            $inventory->load('warehouse');

            $tenant = app(CurrentTenant::class)->tenant();
            $currency = $tenant->currency;
            $today = now($tenant->timezone)->toDateString();

            $lines = $inventory->lines()->with('article.unit')->whereNotNull('counted_quantity')->get()
                ->sortBy(fn (StockInventoryLine $line) => mb_strtolower($line->article->name));

            $gain = '0';
            $loss = '0';

            foreach ($lines as $line) {
                $variance = bcsub((string) $line->counted_quantity, (string) $line->system_quantity, 3);
                $value = '0';

                if (bccomp($variance, '0', 3) < 0) {
                    $value = bcmul($this->applyLoss($inventory, $line, bcmul($variance, '-1', 3), $currency), '-1', 4);
                    $loss = bcadd($loss, bcmul($value, '-1', 4), 4);
                } elseif (bccomp($variance, '0', 3) > 0) {
                    $this->assertExpiryProvided($line);

                    $allocation = $this->stock->adjustGain(
                        $inventory,
                        $line,
                        $variance,
                        $this->lastPurchaseCost($line->article),
                        $line->article->track_expiry ? $line->expiry_date?->toDateString() : null,
                        $today,
                        $currency,
                    );

                    $value = (string) $allocation->value;
                    $gain = bcadd($gain, $value, 4);
                }

                $line->forceFill(['variance' => $variance, 'variance_value' => $value])->save();
            }

            $inventory->forceFill([
                'number' => sprintf('INV-%06d', $this->sequences->next($tenant->id, 'stock_inventory')),
                'status' => InventoryStatus::Validated,
                'total_gain' => $gain,
                'total_loss' => $loss,
                'validated_at' => now(),
                'validated_by' => auth()->id(),
            ])->save();

            return $this->fresh($inventory);
        });
    }

    public function delete(StockInventory $inventory): void
    {
        DB::transaction(function () use ($inventory): void {
            $this->lockTenant();
            $inventory->refresh();

            if ($inventory->status === InventoryStatus::Validated) {
                throw new BusinessRuleException(
                    'Un inventaire validé ne peut pas être supprimé : il garde la trace des ajustements du stock.',
                    'inventory_not_deletable',
                );
            }

            $inventory->lines()->delete();
            $inventory->delete();
        });
    }

    // ------------------------------------------------------------------ Calculs

    /**
     * Retire un manque des lots, le lot qui expire en premier d'abord (les lots expirés aussi : ils sont présents).
     * Renvoie la valeur perdue (positive).
     */
    private function applyLoss(StockInventory $inventory, StockInventoryLine $line, string $loss, string $currency): string
    {
        $article = $line->article;

        $lots = StockLot::query()
            ->where('article_id', $article->id)
            ->where('warehouse_id', $inventory->warehouse_id)
            ->where('quantity_remaining', '>', 0)
            ->whereNull('voided_at')
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('received_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $available = $lots->reduce(fn (string $sum, StockLot $lot) => bcadd($sum, (string) $lot->quantity_remaining, 3), '0');

        if (bccomp($available, $loss, 3) < 0) {
            $decimals = (bool) $article->unit->allows_decimals;
            $symbol = $article->unit->symbol;

            throw new BusinessRuleException(
                "Le stock de « {$article->name} » a changé depuis le comptage : il reste ".Quantity::format($available, $decimals)." {$symbol}, impossible de retirer ".Quantity::format($loss, $decimals)." {$symbol}. Reprenez le comptage de cette ligne.",
                'inventory_stale',
            );
        }

        $remaining = $loss;
        $value = '0';

        foreach ($lots as $lot) {
            if (bccomp($remaining, '0', 3) <= 0) {
                break;
            }

            $take = bccomp((string) $lot->quantity_remaining, $remaining, 3) <= 0
                ? (string) $lot->quantity_remaining
                : $remaining;

            $allocation = $this->stock->adjustLoss($inventory, $line, $lot, $take, $currency);

            $value = bcadd($value, (string) $allocation->value, 4);
            $remaining = bcsub($remaining, $take, 3);
        }

        return $value;
    }

    /**
     * Dernier coût d'achat de l'article (lot issu d'une entrée, le plus récent) ; zéro s'il n'a jamais été acheté.
     */
    private function lastPurchaseCost(Article $article): string
    {
        $cost = DB::table('stock_lots')
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('article_id', $article->id)
            ->whereNotNull('stock_entry_line_id')
            ->whereNull('voided_at')
            ->orderByDesc('received_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('unit_cost');

        return $cost === null ? '0.000000' : bcadd((string) $cost, '0', 6);
    }

    private function assertExpiryProvided(StockInventoryLine $line): void
    {
        $article = $line->article;
        $variance = bcsub((string) $line->counted_quantity, (string) $line->system_quantity, 3);

        if ($article->track_expiry && bccomp($variance, '0', 3) > 0 && $line->expiry_date === null) {
            throw new BusinessRuleException(
                "Indiquez la date d'expiration du stock en excédent de « {$article->name} » avant de continuer.",
                'expiry_required',
            );
        }
    }

    /**
     * @param  list<string>  $articleIds
     * @return array<string, string>
     */
    private function systemQuantities(array $articleIds, string $warehouseId): array
    {
        if ($articleIds === []) {
            return [];
        }

        return DB::table('stock_lots')
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('warehouse_id', $warehouseId)
            ->whereNull('voided_at')
            ->where('quantity_remaining', '>', 0)
            ->whereIn('article_id', $articleIds)
            ->groupBy('article_id')
            ->selectRaw('article_id, SUM(quantity_remaining) AS quantity')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->article_id => bcadd((string) $row->quantity, '0', 3)])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function scopeArticles(array $data, Warehouse $warehouse): array
    {
        $inStock = fn () => DB::table('stock_lots')
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('warehouse_id', $warehouse->id)
            ->whereNull('voided_at')
            ->where('quantity_remaining', '>', 0);

        if ($data['scope'] === 'all') {
            return $inStock()->distinct()->pluck('article_id')->all();
        }

        if ($data['scope'] === 'category') {
            $ids = Article::query()->where('category_id', $data['category_id'])->pluck('id')->all();

            return $ids === [] ? [] : $inStock()->whereIn('article_id', $ids)->distinct()->pluck('article_id')->all();
        }

        $requested = array_values(array_unique($data['article_ids']));
        $found = Article::query()->whereIn('id', $requested)->pluck('id')->all();

        if (count($found) !== count($requested)) {
            throw ValidationException::withMessages(['article_ids' => 'Un des articles choisis est introuvable.']);
        }

        return $found;
    }

    private function assertCounting(StockInventory $inventory): void
    {
        if ($inventory->status !== InventoryStatus::Counting) {
            throw new BusinessRuleException(
                "Cet inventaire n'est plus en cours de comptage : ses quantités ne peuvent plus être modifiées. Reprenez le comptage pour les corriger.",
                'inventory_not_counting',
            );
        }
    }

    /**
     * Toutes les opérations de stock d'une entreprise passent l'une après l'autre.
     */
    private function lockTenant(): void
    {
        DB::table('tenants')->where('id', app(CurrentTenant::class)->id())->lockForUpdate()->first();
    }

    private function fresh(StockInventory $inventory): StockInventory
    {
        $inventory->refresh()->load([
            'warehouse', 'category', 'creator:id,name', 'validator:id,name',
            'lines.article.unit', 'lines.allocations.lot',
        ]);

        $inventory->loadCount([
            'lines',
            'lines as counted_count' => fn ($query) => $query->whereNotNull('counted_quantity'),
        ]);

        return $inventory;
    }
}