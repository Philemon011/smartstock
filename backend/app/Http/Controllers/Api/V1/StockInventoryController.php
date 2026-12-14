<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InventoryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockInventoryRequest;
use App\Http\Resources\StockInventoryResource;
use App\Models\StockInventory;
use App\Models\StockInventoryLine;
use App\Services\StockInventoryService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StockInventoryController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private readonly StockInventoryService $inventories)
    {
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', StockInventory::class);

        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(InventoryStatus::class)],
            'warehouse_id' => ['nullable', 'string', 'size:26'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [
            'status.enum' => "Ce statut n'est pas valide.",
        ]);

        $search = trim((string) ($filters['search'] ?? ''));

        $paginator = StockInventory::query()
            ->with(['warehouse:id,name', 'category:id,name'])
            ->withCount([
                'lines',
                'lines as counted_count' => fn ($query) => $query->whereNotNull('counted_quantity'),
            ])
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($search !== '', fn ($q) => $q->where('number', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'data' => StockInventoryResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'can' => [
                    'create' => app(CurrentTenant::class)->tenant()->isWritable()
                        && Gate::allows('create', StockInventory::class),
                ],
            ],
        ]);
    }

    public function show(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('view', $stockInventory);

        return $this->respond($request, $this->load($stockInventory));
    }

    public function store(StockInventoryRequest $request): JsonResponse
    {
        return $this->respond($request, $this->inventories->create($request->validated()), 201);
    }

    public function saveCounts(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.id' => ['required', 'string', 'size:26'],
            'lines.*.counted_quantity' => ['nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,3})?$/'],
            'lines.*.note' => ['nullable', 'string', 'max:200'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'lines.required' => 'Aucune quantité à enregistrer.',
            'lines.*.id.required' => 'Ligne invalide.',
            'lines.*.counted_quantity.regex' => 'La quantité comptée est invalide : utilisez des chiffres avec au plus 3 décimales.',
            'lines.*.note.max' => 'La note ne peut pas dépasser 200 caractères.',
            'lines.*.expiry_date.date_format' => "La date d'expiration est invalide.",
        ]);

        $lines = array_map(fn (array $line) => [
            'id' => $line['id'],
            'counted_quantity' => $line['counted_quantity'] ?? null,
            'note' => isset($line['note']) && trim($line['note']) !== '' ? trim($line['note']) : null,
            'expiry_date' => $line['expiry_date'] ?? null,
        ], $data['lines']);

        return $this->respond($request, $this->inventories->saveCounts($stockInventory, $lines));
    }

    public function addLine(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        $data = $request->validate([
            'article_id' => ['required', 'string', 'size:26'],
        ], [
            'article_id.required' => 'Choisissez un article.',
        ]);

        return $this->respond($request, $this->inventories->addLine($stockInventory, $data['article_id']), 201);
    }

    public function removeLine(Request $request, StockInventory $stockInventory, StockInventoryLine $line): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        return $this->respond($request, $this->inventories->removeLine($stockInventory, $line));
    }

    public function finish(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        return $this->respond($request, $this->inventories->finish($stockInventory));
    }

    public function reopen(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        return $this->respond($request, $this->inventories->reopen($stockInventory));
    }

    public function validateInventory(Request $request, StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('update', $stockInventory);

        return $this->respond($request, $this->inventories->validate($stockInventory));
    }

    public function destroy(StockInventory $stockInventory): JsonResponse
    {
        Gate::authorize('delete', $stockInventory);

        $this->inventories->delete($stockInventory);

        return response()->json(null, 204);
    }

    private function load(StockInventory $inventory): StockInventory
    {
        $inventory->load([
            'warehouse', 'category', 'creator:id,name', 'validator:id,name',
            'lines.article.unit', 'lines.allocations.lot',
        ]);

        $inventory->loadCount([
            'lines',
            'lines as counted_count' => fn ($query) => $query->whereNotNull('counted_quantity'),
        ]);

        return $inventory;
    }

    private function respond(Request $request, StockInventory $inventory, int $status = 200): JsonResponse
    {
        return response()->json(['data' => (new StockInventoryResource($inventory))->resolve($request)], $status);
    }
}