<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // 1. Journal Entry Maker-Checker & Zero-Spoofing CHECK Constraints (GAP-P14-04 / SEC-P14-14)
        // Exempt entry_type = 'reversal' because JournalPostingService::reverse() creates and posts
        // the reversal journal atomically under the reversing Checker's user ID.
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT chk_journal_entries_maker_checker CHECK (entry_type = 'reversal' OR posted_by IS NULL OR created_by IS NULL OR posted_by <> created_by)");
        DB::statement('ALTER TABLE journal_entries ADD CONSTRAINT chk_journal_entries_zero_spoofing CHECK (NOT (posted_by IS NOT NULL AND posted_by_rule_id IS NOT NULL))');

        // 2. Database-Level Immutability Triggers (GAP-P14-04 / SEC-P14-13 & SEC-P14-15)
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_journal_entries_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status IN ('posted', 'reversed') THEN
                        RAISE EXCEPTION 'journal_entries row #% (status %) is immutable and cannot be deleted.', OLD.id, OLD.status
                            USING ERRCODE = 'P0001';
                    END IF;
                    RETURN OLD;
                END IF;

                -- UPDATE
                IF OLD.status = 'reversed' THEN
                    RAISE EXCEPTION 'journal_entries row #% (status reversed) is strictly immutable.', OLD.id
                        USING ERRCODE = 'P0001';
                END IF;

                IF OLD.status = 'posted' THEN
                    IF NEW.status = 'reversed'
                       AND OLD.reversed_entry_id IS NULL
                       AND NEW.reversed_entry_id IS NOT NULL
                       AND NEW.organization_id = OLD.organization_id
                       AND NEW.fiscal_period_id = OLD.fiscal_period_id
                       AND NEW.business_transaction_id IS NOT DISTINCT FROM OLD.business_transaction_id
                       AND NEW.entry_number = OLD.entry_number
                       AND NEW.entry_date = OLD.entry_date
                       AND NEW.entry_type = OLD.entry_type
                       AND NEW.reference IS NOT DISTINCT FROM OLD.reference
                       AND NEW.description IS NOT DISTINCT FROM OLD.description
                       AND NEW.posted_at IS NOT DISTINCT FROM OLD.posted_at
                       AND NEW.posted_by IS NOT DISTINCT FROM OLD.posted_by
                       AND NEW.posted_by_rule_id IS NOT DISTINCT FROM OLD.posted_by_rule_id
                       AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                    THEN
                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION 'journal_entries row #% (status posted) is immutable; only posted -> reversed metadata transition is allowed.', OLD.id
                        USING ERRCODE = 'P0001';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_journal_entries_immutable
            BEFORE UPDATE OR DELETE ON journal_entries
            FOR EACH ROW
            EXECUTE FUNCTION prevent_journal_entries_mutation();

            CREATE OR REPLACE FUNCTION prevent_journal_lines_mutation()
            RETURNS trigger AS $$
            DECLARE
                v_status VARCHAR(30);
                v_old_status VARCHAR(30);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT status INTO v_old_status FROM journal_entries WHERE id = OLD.journal_entry_id;
                    IF v_old_status IN ('posted', 'reversed') THEN
                        RAISE EXCEPTION 'journal_lines for % journal #% are immutable (operation % rejected).', v_old_status, OLD.journal_entry_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT status INTO v_status FROM journal_entries WHERE id = NEW.journal_entry_id;
                    IF v_status IN ('posted', 'reversed') THEN
                        RAISE EXCEPTION 'journal_lines for % journal #% are immutable (operation % rejected).', v_status, NEW.journal_entry_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                    RETURN NEW;
                END IF;

                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_journal_lines_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON journal_lines
            FOR EACH ROW
            EXECUTE FUNCTION prevent_journal_lines_mutation();

            CREATE OR REPLACE FUNCTION prevent_audit_logs_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs is strictly append-only and immutable (operation % rejected).', TG_OP
                    USING ERRCODE = 'P0001';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_audit_logs_immutable
            BEFORE UPDATE OR DELETE ON audit_logs
            FOR EACH ROW
            EXECUTE FUNCTION prevent_audit_logs_mutation();

            CREATE OR REPLACE FUNCTION prevent_receivable_ledger_entries_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'receivable_ledger_entries is strictly append-only and immutable (operation % rejected).', TG_OP
                    USING ERRCODE = 'P0001';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_receivable_ledger_entries_immutable
            BEFORE UPDATE OR DELETE ON receivable_ledger_entries
            FOR EACH ROW
            EXECUTE FUNCTION prevent_receivable_ledger_entries_mutation();

            CREATE OR REPLACE FUNCTION prevent_credit_balance_ledger_entries_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'credit_balance_ledger_entries is strictly append-only and immutable (operation % rejected).', TG_OP
                    USING ERRCODE = 'P0001';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_credit_balance_ledger_entries_immutable
            BEFORE UPDATE OR DELETE ON credit_balance_ledger_entries
            FOR EACH ROW
            EXECUTE FUNCTION prevent_credit_balance_ledger_entries_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS trg_credit_balance_ledger_entries_immutable ON credit_balance_ledger_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_credit_balance_ledger_entries_mutation()');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_receivable_ledger_entries_immutable ON receivable_ledger_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_receivable_ledger_entries_mutation()');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_logs_immutable ON audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_audit_logs_mutation()');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_journal_lines_immutable ON journal_lines');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_journal_lines_mutation()');

        DB::unprepared('DROP TRIGGER IF EXISTS trg_journal_entries_immutable ON journal_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_journal_entries_mutation()');

        DB::statement('ALTER TABLE journal_entries DROP CONSTRAINT IF EXISTS chk_journal_entries_zero_spoofing');
        DB::statement('ALTER TABLE journal_entries DROP CONSTRAINT IF EXISTS chk_journal_entries_maker_checker');
    }
};
