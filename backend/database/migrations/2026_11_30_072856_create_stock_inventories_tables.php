<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_inventories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 20)->nullable();
            $table->string('status', 20)->default('counting');
            $table->foreignUlid('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('scope', 20);
            $table->foreignUlid('category_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('blind')->default(false);
            $table->string('notes', 500)->nullable();
            $table->decimal('total_gain', 19, 4)->nullable();
            $table->decimal('total_loss', 19, 4)->nullable();
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->foreignUlid('validated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'status']);
            $table->index('warehouse_id');
        });

        DB::statement("ALTER TABLE stock_inventories ADD CONSTRAINT stock_inventories_status_check CHECK (status IN ('counting', 'review', 'validated'))");
        DB::statement("ALTER TABLE stock_inventories ADD CONSTRAINT stock_inventories_scope_check CHECK (scope IN ('all', 'category', 'selection'))");
        DB::statement("ALTER TABLE stock_inventories ADD CONSTRAINT stock_inventories_number_check CHECK (status <> 'validated' OR number IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX stock_inventories_one_open_per_warehouse ON stock_inventories (warehouse_id) WHERE status <> 'validated'");

        Schema::create('stock_inventory_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('stock_inventory_id')->constrained('stock_inventories')->cascadeOnDelete();
            $table->foreignUlid('article_id')->constrained()->restrictOnDelete();
            $table->boolean('is_manual')->default(false);
            $table->decimal('system_quantity', 18, 3)->default(0);
            $table->decimal('counted_quantity', 18, 3)->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->string('note', 200)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('variance', 18, 3)->nullable();
            $table->decimal('variance_value', 19, 4)->nullable();
            $table->timestamps();

            $table->unique(['stock_inventory_id', 'article_id']);
            $table->index('article_id');
        });

        DB::statement('ALTER TABLE stock_inventory_lines ADD CONSTRAINT stock_inventory_lines_quantities_check CHECK (system_quantity >= 0 AND (counted_quantity IS NULL OR counted_quantity >= 0))');

        Schema::create('stock_inventory_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('stock_inventory_line_id')->constrained('stock_inventory_lines')->cascadeOnDelete();
            $table->foreignUlid('lot_id')->constrained('stock_lots')->noActionOnDelete();
            $table->string('direction', 3);
            $table->decimal('quantity', 18, 3);
            $table->decimal('unit_cost', 19, 6);
            $table->decimal('value', 19, 4);
            $table->timestamp('created_at')->useCurrent();

            $table->index('stock_inventory_line_id');
            $table->index('lot_id');
        });

        DB::statement("ALTER TABLE stock_inventory_allocations ADD CONSTRAINT stock_inventory_allocations_check CHECK (direction IN ('in', 'out') AND quantity > 0 AND unit_cost >= 0 AND value >= 0)");

        // Un lot d'ajustement (excédent d'inventaire) a pour origine une ligne d'inventaire.
        Schema::table('stock_lots', function (Blueprint $table) {
            $table->foreignUlid('stock_inventory_line_id')->nullable()->constrained('stock_inventory_lines')->noActionOnDelete();
            $table->index('stock_inventory_line_id');
        });

        DB::statement('ALTER TABLE stock_lots DROP CONSTRAINT IF EXISTS stock_lots_single_origin');
        DB::statement('ALTER TABLE stock_lots ADD CONSTRAINT stock_lots_single_origin CHECK (num_nonnulls(stock_entry_line_id, stock_transfer_line_id, stock_inventory_line_id) = 1)');

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignUlid('stock_inventory_id')->nullable()->constrained('stock_inventories')->noActionOnDelete();
            $table->index('stock_inventory_id');
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_stock_lots() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
            RAISE EXCEPTION 'Un lot ne peut pas être supprimé.' USING ERRCODE = 'check_violation';
        END IF;

        RETURN OLD;
    END IF;

    IF NEW.article_id <> OLD.article_id
       OR NEW.warehouse_id <> OLD.warehouse_id
       OR NEW.stock_entry_line_id IS DISTINCT FROM OLD.stock_entry_line_id
       OR NEW.stock_transfer_line_id IS DISTINCT FROM OLD.stock_transfer_line_id
       OR NEW.stock_inventory_line_id IS DISTINCT FROM OLD.stock_inventory_line_id
       OR NEW.source_lot_id IS DISTINCT FROM OLD.source_lot_id
       OR NEW.quantity_initial <> OLD.quantity_initial
       OR NEW.total_cost <> OLD.total_cost
       OR NEW.unit_cost <> OLD.unit_cost THEN
        RAISE EXCEPTION 'Les données d''origine d''un lot ne peuvent pas être modifiées.' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION guard_stock_inventories() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'validated' AND EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
            RAISE EXCEPTION 'Un inventaire validé ne peut pas être supprimé.' USING ERRCODE = 'check_violation';
        END IF;
        RETURN OLD;
    END IF;

    IF OLD.status = 'validated' THEN
        RAISE EXCEPTION 'Un inventaire validé ne peut plus être modifié.' USING ERRCODE = 'check_violation';
    END IF;

    IF NEW.warehouse_id <> OLD.warehouse_id THEN
        RAISE EXCEPTION 'L''entrepôt d''un inventaire ne peut pas changer.' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER stock_inventories_guard BEFORE UPDATE OR DELETE ON stock_inventories
FOR EACH ROW EXECUTE FUNCTION guard_stock_inventories();

CREATE OR REPLACE FUNCTION guard_stock_inventory_lines() RETURNS trigger AS $$
DECLARE
    parent_status text;
BEGIN
    IF TG_OP = 'INSERT' THEN
        SELECT status INTO parent_status FROM stock_inventories WHERE id = NEW.stock_inventory_id;
        IF parent_status <> 'counting' THEN
            RAISE EXCEPTION 'Les lignes d''un inventaire ne peuvent être ajoutées que pendant le comptage.' USING ERRCODE = 'check_violation';
        END IF;
        RETURN NEW;
    END IF;

    SELECT status INTO parent_status FROM stock_inventories WHERE id = OLD.stock_inventory_id;

    IF parent_status = 'validated' AND EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
        RAISE EXCEPTION 'Les lignes d''un inventaire validé ne peuvent plus être modifiées.' USING ERRCODE = 'check_violation';
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER stock_inventory_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON stock_inventory_lines
FOR EACH ROW EXECUTE FUNCTION guard_stock_inventory_lines();

CREATE OR REPLACE FUNCTION guard_stock_inventory_allocations() RETURNS trigger AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
        RAISE EXCEPTION 'Le détail des ajustements d''un inventaire ne peut pas être modifié.' USING ERRCODE = 'check_violation';
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER stock_inventory_allocations_guard BEFORE UPDATE OR DELETE ON stock_inventory_allocations
FOR EACH ROW EXECUTE FUNCTION guard_stock_inventory_allocations();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS stock_inventory_allocations_guard ON stock_inventory_allocations;
DROP TRIGGER IF EXISTS stock_inventory_lines_guard ON stock_inventory_lines;
DROP TRIGGER IF EXISTS stock_inventories_guard ON stock_inventories;
DROP FUNCTION IF EXISTS guard_stock_inventory_allocations();
DROP FUNCTION IF EXISTS guard_stock_inventory_lines();
DROP FUNCTION IF EXISTS guard_stock_inventories();
SQL);

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_inventory_id');
        });

        DB::statement('ALTER TABLE stock_lots DROP CONSTRAINT IF EXISTS stock_lots_single_origin');

        Schema::table('stock_lots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_inventory_line_id');
        });

        DB::statement('ALTER TABLE stock_lots ADD CONSTRAINT stock_lots_single_origin CHECK ((stock_entry_line_id IS NOT NULL) <> (stock_transfer_line_id IS NOT NULL))');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_stock_lots() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
            RAISE EXCEPTION 'Un lot ne peut pas être supprimé.' USING ERRCODE = 'check_violation';
        END IF;

        RETURN OLD;
    END IF;

    IF NEW.article_id <> OLD.article_id
       OR NEW.warehouse_id <> OLD.warehouse_id
       OR NEW.stock_entry_line_id IS DISTINCT FROM OLD.stock_entry_line_id
       OR NEW.stock_transfer_line_id IS DISTINCT FROM OLD.stock_transfer_line_id
       OR NEW.source_lot_id IS DISTINCT FROM OLD.source_lot_id
       OR NEW.quantity_initial <> OLD.quantity_initial
       OR NEW.total_cost <> OLD.total_cost
       OR NEW.unit_cost <> OLD.unit_cost THEN
        RAISE EXCEPTION 'Les données d''origine d''un lot ne peuvent pas être modifiées.' USING ERRCODE = 'check_violation';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;
SQL);

        Schema::dropIfExists('stock_inventory_allocations');
        Schema::dropIfExists('stock_inventory_lines');
        Schema::dropIfExists('stock_inventories');
    }
};