<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Upgrade reconciliations table (non-destructive)
        Schema::table('reconciliations', function (Blueprint $table) {
            $table->decimal('statement_opening_balance', 18, 2)->default(0.00)->after('period_end');
            $table->decimal('statement_total_debits', 18, 2)->default(0.00)->after('statement_opening_balance');
            $table->decimal('statement_total_credits', 18, 2)->default(0.00)->after('statement_total_debits');
            $table->decimal('ledger_opening_balance', 18, 2)->default(0.00)->after('bank_balance');
            $table->decimal('ledger_total_debits', 18, 2)->default(0.00)->after('ledger_opening_balance');
            $table->decimal('ledger_total_credits', 18, 2)->default(0.00)->after('ledger_total_debits');
            $table->decimal('matched_bank_total', 18, 2)->default(0.00)->after('difference');
            $table->decimal('matched_ledger_total', 18, 2)->default(0.00)->after('matched_bank_total');
            $table->decimal('reconciling_items_net', 18, 2)->default(0.00)->after('matched_ledger_total');
            $table->decimal('unexplained_difference', 18, 2)->default(0.00)->after('reconciling_items_net');
            $table->foreignId('submitted_by')->nullable()->after('completed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            $table->foreignId('rejected_by')->nullable()->after('submitted_at')->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('rejection_reason')->nullable()->after('rejected_at');
            $table->foreignId('reopened_by')->nullable()->after('rejection_reason')->constrained('users')->restrictOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('reopened_by');
            $table->text('reopen_reason')->nullable()->after('reopened_at');
            $table->string('idempotency_key', 100)->nullable()->after('reopen_reason');

            $table->unique(['organization_id', 'idempotency_key'], 'uk_recon_org_idem');
        });

        // 2. Create reconciliation_match_groups table (L3/L4 Aggregate N:1 & 1:N)
        Schema::create('reconciliation_match_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('reconciliation_id')->constrained('reconciliations')->cascadeOnDelete();
            $table->string('group_code', 60);
            $table->string('match_level', 5)->default('L3');
            $table->string('group_type', 30);
            $table->decimal('bank_total', 18, 2);
            $table->decimal('ledger_total', 18, 2);
            $table->string('status', 25)->default('suggested');
            $table->text('evidence')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'reconciliation_id', 'group_code'], 'uk_rmg_org_rec_code');
            $table->index(['organization_id', 'reconciliation_id', 'status'], 'idx_rmg_org_rec_status');
        });

        // 3. Upgrade reconciliation_items table (non-destructive)
        Schema::table('reconciliation_items', function (Blueprint $table) {
            $table->foreignId('match_group_id')
                ->nullable()
                ->after('reconciliation_id')
                ->constrained('reconciliation_match_groups')
                ->restrictOnDelete();
            $table->string('item_type', 40)->default('matched_pair')->after('journal_line_id');
            $table->string('reconciliation_side', 15)->default('both')->after('item_type');
            $table->decimal('signed_adjustment_amount', 18, 2)->default(0.00)->after('amount');
            $table->decimal('confidence_score', 5, 4)->nullable()->after('signed_adjustment_amount');
            $table->jsonb('match_metadata')->nullable()->after('evidence');
            $table->foreignId('adjustment_journal_entry_id')
                ->nullable()
                ->after('match_metadata')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->after('matched_at')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->after('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->text('rejection_reason')->nullable()->after('approved_at');

            $table->index(['organization_id', 'match_group_id'], 'idx_ri_org_group');
            $table->index(['organization_id', 'item_type', 'match_status'], 'idx_ri_org_type_status');
        });

        // 4. Create append-only immutable reconciliation_events table (no updated_at)
        Schema::create('reconciliation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('reconciliation_id')->constrained('reconciliations')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'reconciliation_id', 'id'], 'idx_rev_org_rec_id');
            $table->index(['organization_id', 'event_type'], 'idx_rev_org_event');
        });

        // 5. Add dedicated reconciliation_status columns to bank_transactions (GAP-R02)
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->string('reconciliation_status', 25)->default('unreconciled')->after('status');
            $table->foreignId('reconciliation_id')
                ->nullable()
                ->after('reconciliation_status')
                ->constrained('reconciliations')
                ->nullOnDelete();
            $table->timestamp('reconciled_at')->nullable()->after('reconciliation_id');

            $table->index(
                ['organization_id', 'bank_account_id', 'reconciliation_status', 'transaction_date'],
                'idx_btx_org_bank_rec_status'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            // Harden reconciliations FKs & CHECK constraints
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_bank_account_id_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_bank_account_id_foreign FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_created_by_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_created_by_foreign FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_completed_by_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_completed_by_foreign FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE RESTRICT');

            DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_status CHECK (status IN ('draft', 'in_progress', 'pending_approval', 'completed', 'rejected', 'cancelled'))");
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_period_range CHECK (period_end >= period_start)');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_totals_non_neg CHECK (statement_total_debits >= 0.00 AND statement_total_credits >= 0.00 AND ledger_total_debits >= 0.00 AND ledger_total_credits >= 0.00 AND matched_bank_total >= 0.00 AND matched_ledger_total >= 0.00)');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_diff_formula CHECK (difference = (bank_balance - book_balance))');
            DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_completed_zero_unexplained CHECK (status != 'completed' OR unexplained_difference = 0.00)");
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_maker_checker CHECK (completed_by IS NULL OR created_by IS NULL OR created_by != completed_by)');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT chk_recon_submitter_checker CHECK (completed_by IS NULL OR submitted_by IS NULL OR submitted_by != completed_by)');
            DB::statement("CREATE UNIQUE INDEX uk_recon_org_bank_period_active ON reconciliations (organization_id, bank_account_id, fiscal_period_id) WHERE status IN ('draft', 'in_progress', 'pending_approval', 'completed')");

            // Constraints on reconciliation_match_groups
            DB::statement("ALTER TABLE reconciliation_match_groups ADD CONSTRAINT chk_rmg_positive_and_balanced CHECK (bank_total > 0.00 AND ledger_total > 0.00 AND (status != 'matched' OR bank_total = ledger_total))");
            DB::statement("ALTER TABLE reconciliation_match_groups ADD CONSTRAINT chk_rmg_level CHECK (match_level IN ('L3', 'L4'))");
            DB::statement("ALTER TABLE reconciliation_match_groups ADD CONSTRAINT chk_rmg_type CHECK (group_type IN ('many_bank_to_one_ledger', 'one_bank_to_many_ledger', 'many_to_many'))");
            DB::statement("ALTER TABLE reconciliation_match_groups ADD CONSTRAINT chk_rmg_status CHECK (status IN ('suggested', 'matched', 'unmatched'))");

            // Harden reconciliation_items FKs, CHECKs, and anti-double-match partial unique indexes
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_bank_transaction_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_bank_transaction_id_foreign FOREIGN KEY (bank_transaction_id) REFERENCES bank_transactions(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_journal_entry_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_journal_line_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_journal_line_id_foreign FOREIGN KEY (journal_line_id) REFERENCES journal_lines(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_matched_by_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_matched_by_foreign FOREIGN KEY (matched_by) REFERENCES users(id) ON DELETE RESTRICT');

            DB::statement("ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_match_level CHECK (match_level IN ('L1', 'L2', 'L3', 'L4'))");
            DB::statement("ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_match_status CHECK (match_status IN ('suggested', 'matched', 'pending_approval', 'approved_exception', 'rejected', 'unmatched'))");
            DB::statement("ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_item_type CHECK (item_type IN ('matched_pair', 'deposit_in_transit', 'outstanding_check', 'bank_fee_unrecorded', 'bank_interest_unrecorded', 'timing_difference', 'bank_error', 'book_error', 'excluded'))");
            DB::statement("ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_side CHECK (reconciliation_side IN ('both', 'bank', 'book'))");
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_amount_positive CHECK (amount > 0.00)');
            DB::statement("ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_source_present CHECK (bank_transaction_id IS NOT NULL OR journal_line_id IS NOT NULL OR item_type IN ('timing_difference', 'bank_error', 'book_error'))");
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT chk_ri_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by)');

            DB::statement("CREATE UNIQUE INDEX uk_ri_org_btx_active_1to1 ON reconciliation_items (organization_id, bank_transaction_id) WHERE bank_transaction_id IS NOT NULL AND match_group_id IS NULL AND match_status IN ('matched', 'approved_exception')");
            DB::statement("CREATE UNIQUE INDEX uk_ri_org_jl_active_1to1 ON reconciliation_items (organization_id, journal_line_id) WHERE journal_line_id IS NOT NULL AND match_group_id IS NULL AND match_status IN ('matched', 'approved_exception')");
            DB::statement("CREATE UNIQUE INDEX uk_ri_org_pair_active ON reconciliation_items (organization_id, reconciliation_id, bank_transaction_id, journal_line_id) WHERE bank_transaction_id IS NOT NULL AND journal_line_id IS NOT NULL AND match_status IN ('matched', 'approved_exception')");

            // Constraints & immutability triggers
            DB::statement("ALTER TABLE reconciliation_events ADD CONSTRAINT chk_rev_event_type CHECK (event_type IN ('SESSION_CREATED', 'AUTO_MATCH_RUN', 'ITEM_MATCHED', 'ITEM_UNMATCHED', 'EXCEPTION_CREATED', 'EXCEPTION_APPROVED', 'EXCEPTION_REJECTED', 'ADJUSTMENT_POSTED', 'SUBMITTED', 'COMPLETED', 'REJECTED', 'REOPENED', 'CANCELLED'))");

            DB::statement("ALTER TABLE bank_transactions ADD CONSTRAINT chk_btx_reconciliation_status CHECK (reconciliation_status IN ('unreconciled', 'suggested', 'matched', 'reconciled', 'excluded'))");

            // Harden bank_accounts.account_id FK -> ON DELETE RESTRICT (GAP-R03)
            DB::statement('ALTER TABLE bank_accounts DROP CONSTRAINT IF EXISTS bank_accounts_account_id_foreign');
            DB::statement('ALTER TABLE bank_accounts ADD CONSTRAINT bank_accounts_account_id_foreign FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT');

            // Extend journal_entry_sources.chk_je_sources_type for Phase 10 adjustment journals (GAP-R07)
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure', 'reconciliation_adjustment'))");

            // Immutability triggers on reconciliation_events and completed reconciliation_items (RSK-R06 & RSK-R15)
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_reconciliation_events_mutation()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'reconciliation_events is strictly append-only and immutable (operation % rejected).', TG_OP
                        USING ERRCODE = 'P0001';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER trg_reconciliation_events_immutable
                BEFORE UPDATE OR DELETE ON reconciliation_events
                FOR EACH ROW
                EXECUTE FUNCTION prevent_reconciliation_events_mutation();

                CREATE OR REPLACE FUNCTION prevent_completed_reconciliation_items_mutation()
                RETURNS trigger AS $$
                DECLARE
                    v_rec_id BIGINT;
                    v_status VARCHAR(30);
                BEGIN
                    v_rec_id := COALESCE(NEW.reconciliation_id, OLD.reconciliation_id);
                    SELECT status INTO v_status FROM reconciliations WHERE id = v_rec_id;
                    IF v_status = 'completed' THEN
                        RAISE EXCEPTION 'reconciliation_items for completed reconciliation #% are immutable (operation % rejected).', v_rec_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER trg_reconciliation_items_lock_on_completed
                BEFORE INSERT OR UPDATE OR DELETE ON reconciliation_items
                FOR EACH ROW
                EXECUTE FUNCTION prevent_completed_reconciliation_items_mutation();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_reconciliation_items_lock_on_completed ON reconciliation_items');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_completed_reconciliation_items_mutation()');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_reconciliation_events_immutable ON reconciliation_events');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_reconciliation_events_mutation()');

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure'))");

            DB::statement('ALTER TABLE bank_accounts DROP CONSTRAINT IF EXISTS bank_accounts_account_id_foreign');
            DB::statement('ALTER TABLE bank_accounts ADD CONSTRAINT bank_accounts_account_id_foreign FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL');

            DB::statement('ALTER TABLE bank_transactions DROP CONSTRAINT IF EXISTS chk_btx_reconciliation_status');
            DB::statement('ALTER TABLE reconciliation_events DROP CONSTRAINT IF EXISTS chk_rev_event_type');

            DB::statement('DROP INDEX IF EXISTS uk_ri_org_pair_active');
            DB::statement('DROP INDEX IF EXISTS uk_ri_org_jl_active_1to1');
            DB::statement('DROP INDEX IF EXISTS uk_ri_org_btx_active_1to1');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_maker_checker');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_source_present');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_amount_positive');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_side');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_item_type');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_match_status');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS chk_ri_match_level');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_matched_by_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_matched_by_foreign FOREIGN KEY (matched_by) REFERENCES users(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_journal_line_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_journal_line_id_foreign FOREIGN KEY (journal_line_id) REFERENCES journal_lines(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_journal_entry_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE reconciliation_items DROP CONSTRAINT IF EXISTS reconciliation_items_bank_transaction_id_foreign');
            DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_bank_transaction_id_foreign FOREIGN KEY (bank_transaction_id) REFERENCES bank_transactions(id) ON DELETE SET NULL');

            DB::statement('DROP INDEX IF EXISTS uk_recon_org_bank_period_active');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_submitter_checker');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_maker_checker');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_completed_zero_unexplained');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_diff_formula');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_totals_non_neg');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_period_range');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS chk_recon_status');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_completed_by_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_completed_by_foreign FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_created_by_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_created_by_foreign FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE reconciliations DROP CONSTRAINT IF EXISTS reconciliations_bank_account_id_foreign');
            DB::statement('ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_bank_account_id_foreign FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE CASCADE');
        }

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_btx_org_bank_rec_status');
            $table->dropForeign(['reconciliation_id']);
            $table->dropColumn(['reconciliation_status', 'reconciliation_id', 'reconciled_at']);
        });

        Schema::dropIfExists('reconciliation_events');

        Schema::table('reconciliation_items', function (Blueprint $table) {
            $table->dropIndex('idx_ri_org_type_status');
            $table->dropIndex('idx_ri_org_group');
            $table->dropForeign(['approved_by']);
            $table->dropForeign(['created_by']);
            $table->dropForeign(['adjustment_journal_entry_id']);
            $table->dropForeign(['match_group_id']);
            $table->dropColumn([
                'match_group_id',
                'item_type',
                'reconciliation_side',
                'signed_adjustment_amount',
                'confidence_score',
                'match_metadata',
                'adjustment_journal_entry_id',
                'created_by',
                'approved_by',
                'approved_at',
                'rejection_reason',
            ]);
        });

        Schema::dropIfExists('reconciliation_match_groups');

        Schema::table('reconciliations', function (Blueprint $table) {
            $table->dropUnique('uk_recon_org_idem');
            $table->dropForeign(['reopened_by']);
            $table->dropForeign(['rejected_by']);
            $table->dropForeign(['submitted_by']);
            $table->dropColumn([
                'statement_opening_balance',
                'statement_total_debits',
                'statement_total_credits',
                'ledger_opening_balance',
                'ledger_total_debits',
                'ledger_total_credits',
                'matched_bank_total',
                'matched_ledger_total',
                'reconciling_items_net',
                'unexplained_difference',
                'submitted_by',
                'submitted_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'reopened_by',
                'reopened_at',
                'reopen_reason',
                'idempotency_key',
            ]);
        });
    }
};
