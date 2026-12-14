<?php

namespace App\Http\Requests;

use App\Models\Category;
use App\Models\StockInventory;
use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class StockInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('create', StockInventory::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $notes = $this->input('notes');
        $notes = is_string($notes) && trim($notes) !== '' ? trim($notes) : null;

        $this->merge([
            'notes' => $notes,
            'category_id' => $this->input('category_id') === '' ? null : $this->input('category_id'),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'string', 'size:26'],
            'scope' => ['required', 'in:all,category,selection'],
            'category_id' => ['nullable', 'required_if:scope,category', 'string', 'size:26'],
            'article_ids' => ['nullable', 'required_if:scope,selection', 'array', 'min:1', 'max:1000'],
            'article_ids.*' => ['string', 'size:26'],
            'blind' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warehouse_id.required' => "Choisissez l'entrepôt à inventorier.",
            'scope.required' => 'Choisissez ce que vous voulez compter.',
            'scope.in' => "Cette portée d'inventaire n'est pas valide.",
            'category_id.required_if' => 'Choisissez la catégorie à compter.',
            'article_ids.required_if' => 'Choisissez au moins un article à compter.',
            'article_ids.min' => 'Choisissez au moins un article à compter.',
            'article_ids.max' => 'Vous ne pouvez pas sélectionner plus de 1000 articles.',
            'blind.boolean' => "L'option de comptage à l'aveugle est invalide.",
            'notes.max' => 'Les notes ne peuvent pas dépasser 500 caractères.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $warehouse = Warehouse::query()->find($this->input('warehouse_id'));

            if ($warehouse === null) {
                $validator->errors()->add('warehouse_id', 'Cet entrepôt est introuvable.');
            } elseif (! $warehouse->is_active) {
                $validator->errors()->add('warehouse_id', 'Cet entrepôt est désactivé. Choisissez-en un autre.');
            }

            if ($this->input('scope') === 'category' && Category::query()->find($this->input('category_id')) === null) {
                $validator->errors()->add('category_id', 'Cette catégorie est introuvable.');
            }
        }];
    }
}