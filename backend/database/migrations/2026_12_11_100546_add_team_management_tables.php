<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable()->after('email_verified_at');
        });

        Schema::create('tenant_invitations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('role', 30);
            $table->string('token_hash', 64)->unique();
            $table->foreignUlid('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('last_sent_at');
            $table->unsignedSmallInteger('send_count')->default(1);
            $table->timestamp('accepted_at')->nullable();
            $table->foreignUlid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignUlid('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement("ALTER TABLE tenant_invitations ADD CONSTRAINT tenant_invitations_role_check CHECK (role IN ('owner', 'admin', 'stock_manager', 'seller', 'viewer'))");
        DB::statement('ALTER TABLE tenant_invitations ADD CONSTRAINT tenant_invitations_email_check CHECK (email = LOWER(BTRIM(email)))');
        DB::statement('ALTER TABLE tenant_invitations ADD CONSTRAINT tenant_invitations_state_check CHECK (NOT (accepted_at IS NOT NULL AND revoked_at IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX tenant_invitations_one_pending ON tenant_invitations (tenant_id, email) WHERE accepted_at IS NULL AND revoked_at IS NULL');

        Schema::create('tenant_member_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_name', 150)->nullable();
            $table->string('subject_email', 254)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION guard_tenant_member_events() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'UPDATE' OR EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
        RAISE EXCEPTION 'L''historique de l''équipe est immuable.' USING ERRCODE = 'check_violation';
    END IF;

    RETURN OLD;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER tenant_member_events_guard BEFORE UPDATE OR DELETE ON tenant_member_events
FOR EACH ROW EXECUTE FUNCTION guard_tenant_member_events();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS tenant_member_events_guard ON tenant_member_events;
DROP FUNCTION IF EXISTS guard_tenant_member_events();
SQL);

        Schema::dropIfExists('tenant_member_events');
        Schema::dropIfExists('tenant_invitations');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_login_at');
        });
    }
};