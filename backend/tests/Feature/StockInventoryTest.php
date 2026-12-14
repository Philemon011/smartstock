<?php

namespace Tests\Feature;

use App\Enums\TenantRole;
use App\Models\Article;
use App\Models\Tenant;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSales;
use Tests\Concerns\InteractsWithStock;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class StockInventoryTest extends TestCase
{
    use InteractsWithSales, InteractsWithStock, InteractsWithTenants;

    private const URL = '/api/v1/stock-inventories';

    // --------------------------------------------------------------- Outils

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function open(Tenant $tenant, array $overrides = []): string
    {
        return $this->postJson(self::URL, array_merge([
            'warehouse_id' => $this->mainWarehouse($tenant)->id,
            'scope' => 'all',
        ], $overrides))->assertCreated()->json('data.id');
    }

    /**
     * @param  array<string, string>  $counts  article_id => quantité comptée
     * @param  array<string, array<string, mixed>>  $extras  article_id => champs en plus (note, expiry_date)
     */
    private function countLines(string $id, array $counts, array $extras = []): \Illuminate\Testing\TestResponse
    {
        $lines = [];

        foreach ($counts as $articleId => $quantity) {
            $lines[] = array_merge(['id' => $this->lineId($id, $articleId), 'counted_quantity' => $quantity], $extras[$articleId] ?? []);
        }

        return $this->putJson(self::URL."/{$id}/lines", ['lines' => $lines]);
    }

    private function lineId(string $inventoryId, string $articleId): string
    {
        return (string) DB::table('stock_inventory_lines')
            ->where('stock_inventory_id', $inventoryId)
            ->where('article_id', $articleId)
            ->value('id');
    }

    private function warehouseNamed(Tenant $tenant, string $name = 'Dépôt Nord'): Warehouse
    {
        $warehouse = (new Warehouse)->forceFill(['tenant_id' => $tenant->id, 'name' => $name]);
        $warehouse->save();

        return $warehouse;
    }

    private function lot(Tenant $tenant, string $code): object
    {
        return DB::table('stock_lots')->where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail();
    }

    private function finishAndValidate(string $id): \Illuminate\Testing\TestResponse
    {
        $this->postJson(self::URL."/{$id}/finish")->assertOk();

        return $this->postJson(self::URL."/{$id}/validate");
    }

    // ----------------------------------------------------- Droits, isolation

    public function test_inventories_are_reserved_to_stock_staff(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);
        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10');

        $this->open($tenant);
        $this->postJson(self::URL.'/'.$this->getJson(self::URL)->json('data.0.id').'/finish')->assertStatus(409);
        $this->deleteJson(self::URL.'/'.$this->getJson(self::URL)->json('data.0.id'))->assertNoContent();

        foreach ([TenantRole::Admin, TenantRole::StockManager] as $role) {
            $this->asMember($this->addMember($tenant, $role), $tenant);
            $id = $this->open($tenant);
            $this->deleteJson(self::URL."/{$id}")->assertNoContent();
        }

        foreach ([TenantRole::Seller, TenantRole::Viewer] as $role) {
            $this->asMember($this->addMember($tenant, $role), $tenant);

            $this->getJson(self::URL)
                ->assertForbidden()
                ->assertJsonPath('message', 'Seuls le propriétaire, les administrateurs et les gestionnaires de stock peuvent gérer les inventaires.');
            $this->postJson(self::URL, ['warehouse_id' => $this->mainWarehouse($tenant)->id, 'scope' => 'all'])->assertForbidden();
        }
    }

    public function test_each_company_only_sees_its_own_inventories(): void
    {
        [$tenantA, $ownerA] = $this->createTenant('a');
        [$tenantB, $ownerB] = $this->createTenant('b');

        $this->asMember($ownerB, $tenantB);
        $this->receive($tenantB, $this->article($tenantB, 'Riz', 'sac'), '10');
        $idB = $this->open($tenantB);

        $this->asMember($ownerA, $tenantA);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::URL."/{$idB}")->assertNotFound();
        $this->postJson(self::URL."/{$idB}/finish")->assertNotFound();
    }

    public function test_inventories_require_a_session_and_a_writable_company(): void
    {
        $this->getJson(self::URL)->assertStatus(401);

        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);
        $this->receive($tenant, $this->article($tenant, 'Riz', 'sac'), '10');

        $tenant->forceFill(['status' => 'expired'])->save();

        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.can.create', false);
        $this->postJson(self::URL, ['warehouse_id' => $this->mainWarehouse($tenant)->id, 'scope' => 'all'])->assertForbidden();
    }

    // -------------------------------------------------------------- Ouverture

    public function test_opening_lists_the_articles_in_stock_including_expired_lots(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $milk = $this->article($tenant, 'Lait', 'sac', ['track_expiry' => true]);
        $this->article($tenant, 'Huile jamais reçue', 'sac');
        $sugar = $this->article($tenant, 'Sucre', 'sac');
        $north = $this->warehouseNamed($tenant);

        $this->receive($tenant, $rice, '12');
        $this->receive($tenant, $rice, '8');
        $this->receive($tenant, $milk, '3', '500', $this->today($tenant, -5), $this->today($tenant, -60));
        $this->receive($tenant, $sugar, '5', '500', null, null, $north->id);

        $response = $this->postJson(self::URL, [
            'warehouse_id' => $this->mainWarehouse($tenant)->id,
            'scope' => 'all',
            'notes' => 'Inventaire de fin de mois',
        ])->assertCreated();

        $response
            ->assertJsonPath('data.status', 'counting')
            ->assertJsonPath('data.status_label', 'En cours de comptage')
            ->assertJsonPath('data.number', null)
            ->assertJsonPath('data.blind', false)
            ->assertJsonPath('data.notes', 'Inventaire de fin de mois')
            ->assertJsonPath('data.lines_count', 2)
            ->assertJsonPath('data.counted_count', 0)
            ->assertJsonPath('data.warehouse.name', 'Entrepôt principal')
            ->assertJsonPath('data.can.count', true)
            ->assertJsonPath('data.can.validate', false);

        $this->assertSame(['Lait', 'Riz'], $response->json('data.lines.*.article.name'));
        $this->assertSame(['3', '20'], $response->json('data.lines.*.system_quantity'));
        $this->assertSame([null, null], $response->json('data.lines.*.counted_quantity'));
    }

    public function test_blind_counting_hides_the_system_quantities_until_review(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '20');

        $id = $this->open($tenant, ['blind' => true]);

        $this->getJson(self::URL."/{$id}")
            ->assertJsonPath('data.blind', true)
            ->assertJsonMissingPath('data.lines.0.system_quantity')
            ->assertJsonMissingPath('data.lines.0.variance');

        $this->countLines($id, [$rice->id => '15'])
            ->assertOk()
            ->assertJsonPath('data.lines.0.counted_quantity', '15')
            ->assertJsonMissingPath('data.lines.0.system_quantity');

        $this->postJson(self::URL."/{$id}/finish")
            ->assertOk()
            ->assertJsonPath('data.status', 'review')
            ->assertJsonPath('data.lines.0.system_quantity', '20')
            ->assertJsonPath('data.lines.0.variance', '-5');

        $this->postJson(self::URL."/{$id}/reopen")
            ->assertOk()
            ->assertJsonMissingPath('data.lines.0.system_quantity');
    }

    public function test_only_one_inventory_can_be_open_per_warehouse(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $north = $this->warehouseNamed($tenant);
        $this->receive($tenant, $rice, '10');
        $this->receive($tenant, $rice, '4', '500', null, null, $north->id);

        $first = $this->open($tenant);

        $this->postJson(self::URL, ['warehouse_id' => $this->mainWarehouse($tenant)->id, 'scope' => 'all'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'inventory_already_open')
            ->assertJsonPath('message', "Un inventaire est déjà en cours pour « Entrepôt principal ». Terminez-le ou supprimez-le avant d'en ouvrir un autre.");

        $this->open($tenant, ['warehouse_id' => $north->id]);

        $this->deleteJson(self::URL."/{$first}")->assertNoContent();
        $this->open($tenant);
    }

    public function test_scopes_empty_results_and_validation(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $category = $this->postJson('/api/v1/categories', ['name' => 'Épicerie'])->assertCreated()->json('data.id');

        $rice = $this->article($tenant, 'Riz', 'sac', ['category_id' => $category]);
        $oil = $this->article($tenant, 'Huile', 'sac');
        $never = $this->article($tenant, 'Jamais reçu', 'sac');
        $this->receive($tenant, $rice, '10');
        $this->receive($tenant, $oil, '5');

        $this->postJson(self::URL, ['warehouse_id' => $this->warehouseNamed($tenant)->id, 'scope' => 'all'])
            ->assertStatus(409)->assertJsonPath('code', 'inventory_empty');

        $byCategory = $this->open($tenant, ['scope' => 'category', 'category_id' => $category]);
        $this->assertSame(['Riz'], $this->getJson(self::URL."/{$byCategory}")->json('data.lines.*.article.name'));
        $this->deleteJson(self::URL."/{$byCategory}")->assertNoContent();

        $selection = $this->open($tenant, ['scope' => 'selection', 'article_ids' => [$oil->id, $never->id]]);
        $this->assertSame(['Huile', 'Jamais reçu'], $this->getJson(self::URL."/{$selection}")->json('data.lines.*.article.name'));
        $this->assertSame(['5', '0'], $this->getJson(self::URL."/{$selection}")->json('data.lines.*.system_quantity'));
        $this->deleteJson(self::URL."/{$selection}")->assertNoContent();

        $this->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'warehouse_id' => "Choisissez l'entrepôt à inventorier.",
                'scope' => 'Choisissez ce que vous voulez compter.',
            ]);

        $main = $this->mainWarehouse($tenant)->id;

        $this->postJson(self::URL, ['warehouse_id' => $main, 'scope' => 'category'])
            ->assertJsonValidationErrors(['category_id' => 'Choisissez la catégorie à compter.']);
        $this->postJson(self::URL, ['warehouse_id' => $main, 'scope' => 'selection'])
            ->assertJsonValidationErrors(['article_ids' => 'Choisissez au moins un article à compter.']);
        $this->postJson(self::URL, ['warehouse_id' => $main, 'scope' => 'selection', 'article_ids' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ']])
            ->assertJsonValidationErrors(['article_ids' => 'Un des articles choisis est introuvable.']);

        $inactive = $this->warehouseNamed($tenant, 'Fermé');
        $inactive->forceFill(['is_active' => false])->save();

        $this->postJson(self::URL, ['warehouse_id' => $inactive->id, 'scope' => 'all'])
            ->assertJsonValidationErrors(['warehouse_id' => 'Cet entrepôt est désactivé. Choisissez-en un autre.']);
    }

    // ---------------------------------------------------------------- Comptage

    public function test_counts_are_saved_with_notes_and_checked(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'kg');
        $sugar = $this->article($tenant, 'Sucre', 'sac');
        $this->receive($tenant, $rice, '20');
        $this->receive($tenant, $sugar, '10');

        $id = $this->open($tenant);

        $this->countLines($id, [$rice->id => '18.5', $sugar->id => '9'], [$rice->id => ['note' => 'Sac éventré']])
            ->assertOk()
            ->assertJsonPath('data.counted_count', 2)
            ->assertJsonPath('data.lines.0.counted_quantity', '18.5')
            ->assertJsonPath('data.lines.0.note', 'Sac éventré')
            ->assertJsonPath('data.lines.0.system_quantity', '20')
            ->assertJsonPath('data.lines.0.variance', '-1.5')
            ->assertJsonPath('data.lines.1.variance', '-1');

        $this->assertNotNull($this->getJson(self::URL."/{$id}")->json('data.lines.0.counted_at'));

        $this->countLines($id, [$sugar->id => '2.5'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.counted_quantity' => "Cette quantité représente 2.5 sac, mais l'unité « Sac » n'accepte pas les décimales."]);

        $this->countLines($id, [$sugar->id => 'abc'])
            ->assertJsonValidationErrors(['lines.0.counted_quantity' => 'La quantité comptée est invalide : utilisez des chiffres avec au plus 3 décimales.']);

        $this->countLines($id, [$sugar->id => '5'], [$sugar->id => ['note' => str_repeat('a', 201)]])
            ->assertJsonValidationErrors(['lines.0.note' => 'La note ne peut pas dépasser 200 caractères.']);

        $this->putJson(self::URL."/{$id}/lines", ['lines' => [['id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'counted_quantity' => '1']]])
            ->assertJsonValidationErrors(['lines.0.id' => "Cette ligne n'appartient pas à cet inventaire."]);

        $this->putJson(self::URL."/{$id}/lines", ['lines' => [['id' => $this->lineId($id, $sugar->id), 'counted_quantity' => null]]])
            ->assertOk()
            ->assertJsonPath('data.counted_count', 1)
            ->assertJsonPath('data.lines.1.counted_quantity', null)
            ->assertJsonPath('data.lines.1.counted_at', null);
    }

    public function test_the_system_quantity_is_read_when_the_count_changes(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac', ['sale_price' => '700']);
        $this->receive($tenant, $rice, '20', '500');

        $id = $this->open($tenant);

        $this->countLines($id, [$rice->id => '15'])->assertJsonPath('data.lines.0.system_quantity', '20');

        $this->sell($tenant, [$this->saleLine($rice, '4')], [$this->pay('cash', '2800')])->assertCreated();

        $this->countLines($id, [$rice->id => '15'])
            ->assertJsonPath('data.lines.0.system_quantity', '20')
            ->assertJsonPath('data.lines.0.variance', '-5');

        $this->countLines($id, [$rice->id => '11'])
            ->assertJsonPath('data.lines.0.system_quantity', '16')
            ->assertJsonPath('data.lines.0.variance', '-5');
    }

    public function test_manual_lines_can_be_added_and_removed(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $oil = $this->article($tenant, 'Huile', 'sac');
        $old = $this->article($tenant, 'Ancien', 'sac', ['is_active' => false]);
        $this->receive($tenant, $rice, '10');

        $id = $this->open($tenant);

        $added = $this->postJson(self::URL."/{$id}/lines", ['article_id' => $oil->id])
            ->assertCreated()
            ->assertJsonPath('data.lines_count', 2);

        $this->assertSame(['Huile', 'Riz'], $added->json('data.lines.*.article.name'));
        $this->assertTrue($added->json('data.lines.0.is_manual'));
        $this->assertSame('0', $added->json('data.lines.0.system_quantity'));

        $this->postJson(self::URL."/{$id}/lines", ['article_id' => $oil->id])
            ->assertStatus(409)->assertJsonPath('code', 'article_already_in_inventory');
        $this->postJson(self::URL."/{$id}/lines", ['article_id' => $old->id])
            ->assertStatus(409)->assertJsonPath('code', 'article_inactive');
        $this->postJson(self::URL."/{$id}/lines", [])
            ->assertStatus(422)->assertJsonValidationErrors(['article_id' => 'Choisissez un article.']);

        $this->deleteJson(self::URL."/{$id}/lines/".$this->lineId($id, $rice->id))
            ->assertStatus(409)->assertJsonPath('code', 'line_not_removable');

        $this->deleteJson(self::URL."/{$id}/lines/".$this->lineId($id, $oil->id))
            ->assertOk()
            ->assertJsonPath('data.lines_count', 1);
    }

    public function test_the_steps_follow_the_cycle(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10');
        $id = $this->open($tenant);

        $this->postJson(self::URL."/{$id}/finish")
            ->assertStatus(409)->assertJsonPath('code', 'inventory_nothing_counted');
        $this->postJson(self::URL."/{$id}/validate")
            ->assertStatus(409)->assertJsonPath('code', 'inventory_not_in_review');
        $this->postJson(self::URL."/{$id}/reopen")
            ->assertStatus(409)->assertJsonPath('code', 'inventory_not_in_review');

        $this->countLines($id, [$rice->id => '10'])->assertOk();
        $this->postJson(self::URL."/{$id}/finish")->assertOk()->assertJsonPath('data.can.validate', true)->assertJsonPath('data.can.count', false);

        $this->countLines($id, [$rice->id => '9'])->assertStatus(409)->assertJsonPath('code', 'inventory_not_counting');
        $this->postJson(self::URL."/{$id}/lines", ['article_id' => $rice->id])->assertStatus(409)->assertJsonPath('code', 'inventory_not_counting');

        $this->postJson(self::URL."/{$id}/reopen")->assertOk()->assertJsonPath('data.status', 'counting');
        $this->countLines($id, [$rice->id => '9'])->assertOk();
    }

    public function test_the_expiry_of_a_surplus_is_required_for_perishable_articles(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $milk = $this->article($tenant, 'Lait', 'sac', ['track_expiry' => true]);
        $this->receive($tenant, $milk, '5', '500', $this->today($tenant, 30));

        $id = $this->open($tenant);
        $this->countLines($id, [$milk->id => '8'])->assertOk();

        $this->postJson(self::URL."/{$id}/finish")
            ->assertStatus(409)
            ->assertJsonPath('code', 'expiry_required')
            ->assertJsonPath('message', "Indiquez la date d'expiration du stock en excédent de « Lait » avant de continuer.");

        $this->countLines($id, [$milk->id => '8'], [$milk->id => ['expiry_date' => $this->today($tenant, 90)]])
            ->assertJsonPath('data.lines.0.expiry_date', $this->today($tenant, 90));

        $this->postJson(self::URL."/{$id}/finish")->assertOk();
    }

    // -------------------------------------------------------------- Validation

    public function test_a_shortage_leaves_the_lots_that_expire_first_and_is_valued_at_cost(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10', '500', null, $this->today($tenant, -10));
        $this->receive($tenant, $rice, '10', '600');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '12'], [$rice->id => ['note' => 'Casse constatée']])->assertOk();

        $response = $this->finishAndValidate($id)->assertOk();

        $response
            ->assertJsonPath('data.number', 'INV-000001')
            ->assertJsonPath('data.status', 'validated')
            ->assertJsonPath('data.total_loss', '4000')
            ->assertJsonPath('data.total_gain', '0')
            ->assertJsonPath('data.lines.0.variance', '-8')
            ->assertJsonPath('data.lines.0.variance_value', '-4000')
            ->assertJsonPath('data.lines.0.allocations.0.direction', 'out')
            ->assertJsonPath('data.lines.0.allocations.0.lot.code', 'LOT-000001')
            ->assertJsonPath('data.lines.0.allocations.0.quantity', '8')
            ->assertJsonPath('data.lines.0.allocations.0.value', '4000')
            ->assertJsonPath('data.can.validate', false)
            ->assertJsonPath('data.can.delete', false);

        $this->assertSame('2', $this->lotRemaining($tenant, 'LOT-000001'));
        $this->assertSame('10', $this->lotRemaining($tenant, 'LOT-000002'));
        $this->assertSame(['-8.000'], DB::table('stock_movements')->where('type', 'inventory_loss')->pluck('quantity')->all());

        $this->getJson("/api/v1/articles/{$rice->id}/stock")->assertJsonPath('data.total', '12');
        $this->getJson('/api/v1/dashboard')->assertJsonPath('data.stock_value', '7000');
    }

    public function test_a_shortage_takes_the_lot_that_expires_first_even_when_expired(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $milk = $this->article($tenant, 'Lait', 'sac', ['track_expiry' => true]);
        $this->receive($tenant, $milk, '4', '500', $this->today($tenant, -3), $this->today($tenant, -60));
        $this->receive($tenant, $milk, '10', '500', $this->today($tenant, 40));

        $id = $this->open($tenant);
        $this->countLines($id, [$milk->id => '12'])->assertOk();

        $this->finishAndValidate($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.variance', '-2')
            ->assertJsonPath('data.lines.0.allocations.0.lot.code', 'LOT-000001');

        $this->assertSame('2', $this->lotRemaining($tenant, 'LOT-000001'));
        $this->assertSame('10', $this->lotRemaining($tenant, 'LOT-000002'));
    }

    public function test_a_surplus_creates_an_adjustment_lot_at_the_last_purchase_cost(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10', '500', null, $this->today($tenant, -10));
        $this->receive($tenant, $rice, '10', '600');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '25'])->assertOk();

        $response = $this->finishAndValidate($id)->assertOk();

        $response
            ->assertJsonPath('data.total_gain', '3000')
            ->assertJsonPath('data.total_loss', '0')
            ->assertJsonPath('data.lines.0.variance', '5')
            ->assertJsonPath('data.lines.0.variance_value', '3000')
            ->assertJsonPath('data.lines.0.allocations.0.direction', 'in')
            ->assertJsonPath('data.lines.0.allocations.0.lot.code', 'LOT-000003')
            ->assertJsonPath('data.lines.0.allocations.0.unit_cost', '600');

        $lot = $this->lot($tenant, 'LOT-000003');

        $this->assertNull($lot->stock_entry_line_id);
        $this->assertNotNull($lot->stock_inventory_line_id);
        $this->assertSame($this->mainWarehouse($tenant)->id, $lot->warehouse_id);
        $this->assertSame($this->today($tenant), $lot->received_date);
        $this->assertNull($lot->expiry_date);
        $this->assertEqualsWithDelta(600.0, (float) $lot->unit_cost, 0.000001);
        $this->assertEqualsWithDelta(3000.0, (float) $lot->total_cost, 0.0001);

        $this->assertSame(['5.000'], DB::table('stock_movements')->where('type', 'inventory_gain')->pluck('quantity')->all());
        $this->getJson("/api/v1/articles/{$rice->id}/stock")->assertJsonPath('data.total', '25');
        $this->getJson('/api/v1/dashboard')->assertJsonPath('data.stock_value', '14000');
    }

    public function test_a_perishable_surplus_keeps_the_given_expiry(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $milk = $this->article($tenant, 'Lait', 'sac', ['track_expiry' => true]);
        $this->receive($tenant, $milk, '5', '500', $this->today($tenant, 30));

        $id = $this->open($tenant);
        $this->countLines($id, [$milk->id => '8'], [$milk->id => ['expiry_date' => $this->today($tenant, 90)]])->assertOk();

        $this->finishAndValidate($id)
            ->assertOk()
            ->assertJsonPath('data.total_gain', '1500')
            ->assertJsonPath('data.lines.0.allocations.0.lot.expiry_date', $this->today($tenant, 90));

        $this->assertSame($this->today($tenant, 90), $this->lot($tenant, 'LOT-000002')->expiry_date);
    }

    public function test_an_article_never_bought_gets_a_surplus_lot_at_zero_cost(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $oil = $this->article($tenant, 'Huile', 'sac');
        $this->receive($tenant, $rice, '10');

        $id = $this->open($tenant);
        $this->postJson(self::URL."/{$id}/lines", ['article_id' => $oil->id])->assertCreated();
        $this->countLines($id, [$oil->id => '4'])->assertOk();

        $this->finishAndValidate($id)
            ->assertOk()
            ->assertJsonPath('data.total_gain', '0')
            ->assertJsonPath('data.lines.0.variance', '4')
            ->assertJsonPath('data.lines.0.variance_value', '0');

        $this->assertEqualsWithDelta(0.0, (float) $this->lot($tenant, 'LOT-000002')->unit_cost, 0.000001);
        $this->assertSame('4', $this->lotRemaining($tenant, 'LOT-000002'));
    }

    public function test_movements_after_the_count_are_kept(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac', ['sale_price' => '700']);
        $this->receive($tenant, $rice, '20', '500');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '15'])->assertOk();

        $this->sell($tenant, [$this->saleLine($rice, '4')], [$this->pay('cash', '2800')])->assertCreated();

        $this->finishAndValidate($id)
            ->assertOk()
            ->assertJsonPath('data.lines.0.variance', '-5')
            ->assertJsonPath('data.total_loss', '2500');

        $this->assertSame('11', $this->lotRemaining($tenant, 'LOT-000001'));
    }

    public function test_a_stale_line_is_refused_with_a_clear_message_and_changes_nothing(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac', ['sale_price' => '700']);
        $this->receive($tenant, $rice, '20', '500');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '12'])->assertOk();

        $this->sell($tenant, [$this->saleLine($rice, '15')], [$this->pay('cash', '10500')])->assertCreated();

        $this->postJson(self::URL."/{$id}/finish")->assertOk();

        $this->postJson(self::URL."/{$id}/validate")
            ->assertStatus(409)
            ->assertJsonPath('code', 'inventory_stale')
            ->assertJsonPath('message', 'Le stock de « Riz » a changé depuis le comptage : il reste 5 sac, impossible de retirer 8 sac. Reprenez le comptage de cette ligne.');

        $this->assertSame('5', $this->lotRemaining($tenant, 'LOT-000001'));
        $this->assertSame(0, DB::table('stock_movements')->where('type', 'like', 'inventory%')->count());
        $this->getJson(self::URL."/{$id}")->assertJsonPath('data.status', 'review')->assertJsonPath('data.number', null);

        $this->postJson(self::URL."/{$id}/reopen")->assertOk();
        $this->countLines($id, [$rice->id => '4'])->assertOk()->assertJsonPath('data.lines.0.variance', '-1');

        $this->finishAndValidate($id)->assertOk();

        $this->assertSame('4', $this->lotRemaining($tenant, 'LOT-000001'));
    }

    public function test_uncounted_lines_are_left_alone(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $oil = $this->article($tenant, 'Huile', 'sac');
        $this->receive($tenant, $rice, '10');
        $this->receive($tenant, $oil, '10');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '8'])->assertOk();

        $response = $this->finishAndValidate($id)->assertOk();

        $response
            ->assertJsonPath('data.lines.0.article.name', 'Huile')
            ->assertJsonPath('data.lines.0.counted_quantity', null)
            ->assertJsonPath('data.lines.0.variance', null)
            ->assertJsonPath('data.lines.1.variance', '-2');

        $this->assertSame('10', $this->lotRemaining($tenant, 'LOT-000002'));
        $this->assertSame('8', $this->lotRemaining($tenant, 'LOT-000001'));
    }

    public function test_a_validated_inventory_cannot_be_changed_or_deleted_and_a_new_one_can_open(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '9'])->assertOk();
        $this->finishAndValidate($id)->assertOk();

        $this->countLines($id, [$rice->id => '5'])->assertStatus(409)->assertJsonPath('code', 'inventory_not_counting');
        $this->postJson(self::URL."/{$id}/validate")->assertStatus(409)->assertJsonPath('code', 'inventory_not_in_review');
        $this->deleteJson(self::URL."/{$id}")->assertStatus(409)->assertJsonPath('code', 'inventory_not_deletable');

        $this->open($tenant);
        $this->open($tenant, ['warehouse_id' => $this->warehouseNamed($tenant)->id, 'scope' => 'selection', 'article_ids' => [$rice->id]]);
    }

    public function test_an_entry_whose_stock_was_adjusted_cannot_be_cancelled(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $entry = $this->receive($tenant, $rice, '10');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '9'])->assertOk();
        $this->finishAndValidate($id)->assertOk();

        $this->postJson("/api/v1/stock-entries/{$entry}/cancel", ['reason' => 'Erreur de saisie'])->assertStatus(409);
    }

    // ----------------------------------------------- Protections, liste

    public function test_records_used_by_an_inventory_are_protected(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $north = $this->warehouseNamed($tenant);
        $this->receive($tenant, $rice, '10', '500', null, null, $north->id);

        $this->open($tenant, ['warehouse_id' => $north->id]);

        $this->deleteJson("/api/v1/warehouses/{$north->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/articles/{$rice->id}")->assertStatus(409);
    }

    public function test_the_list_supports_filters(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $north = $this->warehouseNamed($tenant);
        $this->receive($tenant, $rice, '10');
        $this->receive($tenant, $rice, '4', '500', null, null, $north->id);

        $first = $this->open($tenant);
        $this->countLines($first, [$rice->id => '9'])->assertOk();
        $this->finishAndValidate($first)->assertOk();
        $this->open($tenant, ['warehouse_id' => $north->id]);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.can.create', true);
        $this->getJson(self::URL.'?status=validated')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.number', 'INV-000001');
        $this->getJson(self::URL.'?status=counting')->assertJsonPath('meta.total', 1);
        $this->getJson(self::URL."?warehouse_id={$north->id}")->assertJsonPath('meta.total', 1);
        $this->getJson(self::URL.'?search=INV-000001')->assertJsonPath('meta.total', 1);
        $this->getJson(self::URL.'?status=inconnu')->assertStatus(422);
    }

    // ------------------------------------------------ Garde-fous PostgreSQL

    private function oneValidatedInventory(): void
    {
        [$tenant, $owner] = $this->createTenant();
        $this->asMember($owner, $tenant);

        $rice = $this->article($tenant, 'Riz', 'sac');
        $this->receive($tenant, $rice, '10');

        $id = $this->open($tenant);
        $this->countLines($id, [$rice->id => '8'])->assertOk();
        $this->finishAndValidate($id)->assertOk();
    }

    public function test_the_database_protects_a_validated_inventory(): void
    {
        $this->oneValidatedInventory();

        $this->expectException(QueryException::class);

        DB::table('stock_inventories')->update(['notes' => 'modifié']);
    }

    public function test_the_database_protects_the_lines_of_a_validated_inventory(): void
    {
        $this->oneValidatedInventory();

        $this->expectException(QueryException::class);

        DB::table('stock_inventory_lines')->update(['counted_quantity' => '1']);
    }

    public function test_the_database_protects_the_adjustments(): void
    {
        $this->oneValidatedInventory();

        $this->expectException(QueryException::class);

        DB::table('stock_inventory_allocations')->delete();
    }

    public function test_the_database_allows_a_single_origin_per_lot(): void
    {
        $this->oneValidatedInventory();

        $this->expectException(QueryException::class);

        DB::table('stock_lots')->where('code', 'LOT-000001')->update(['stock_inventory_line_id' => DB::table('stock_inventory_lines')->value('id')]);
    }
}