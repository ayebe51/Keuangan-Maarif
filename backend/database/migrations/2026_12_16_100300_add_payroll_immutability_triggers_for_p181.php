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

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_locked_attendance_records_mutation()
            RETURNS trigger AS $$
            DECLARE
                v_period_status VARCHAR(30);
                v_period_id BIGINT;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    v_period_id := OLD.attendance_period_id;
                    SELECT status INTO v_period_status FROM attendance_periods WHERE id = v_period_id;
                    IF v_period_status IN ('approved', 'locked') THEN
                        RAISE EXCEPTION 'attendance_records for % attendance_period #% are immutable (operation % rejected).', v_period_status, v_period_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    v_period_id := NEW.attendance_period_id;
                    SELECT status INTO v_period_status FROM attendance_periods WHERE id = v_period_id;
                    IF v_period_status IN ('approved', 'locked') THEN
                        RAISE EXCEPTION 'attendance_records for % attendance_period #% are immutable (operation % rejected).', v_period_status, v_period_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                    RETURN NEW;
                END IF;

                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_attendance_records_locked_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON attendance_records
            FOR EACH ROW
            EXECUTE FUNCTION prevent_locked_attendance_records_mutation();

            CREATE OR REPLACE FUNCTION prevent_approved_payroll_runs_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.status IN ('approved', 'partially_disbursed', 'disbursed') THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'payroll_runs row #% (status %) is immutable and cannot be deleted.', OLD.id, OLD.status
                            USING ERRCODE = 'P0001';
                    END IF;

                    -- Allow only settlement progress updates from PayrollDisbursementService
                    IF NEW.organization_id = OLD.organization_id
                       AND NEW.run_number = OLD.run_number
                       AND NEW.attendance_period_id = OLD.attendance_period_id
                       AND NEW.fiscal_period_id = OLD.fiscal_period_id
                       AND NEW.accrual_date = OLD.accrual_date
                       AND NEW.staff_count = OLD.staff_count
                       AND NEW.total_gross_amount = OLD.total_gross_amount
                       AND NEW.total_penalty_amount = OLD.total_penalty_amount
                       AND NEW.total_recognized_expense = OLD.total_recognized_expense
                       AND NEW.total_withholding_amount = OLD.total_withholding_amount
                       AND NEW.total_net_payable = OLD.total_net_payable
                       AND NEW.journal_entry_id IS NOT DISTINCT FROM OLD.journal_entry_id
                       AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                       AND NEW.approved_by IS NOT DISTINCT FROM OLD.approved_by
                       AND NEW.status IN ('approved', 'partially_disbursed', 'disbursed')
                    THEN
                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION 'payroll_runs row #% (status %) financial fields are immutable.', OLD.id, OLD.status
                        USING ERRCODE = 'P0001';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_payroll_runs_approved_immutable
            BEFORE UPDATE OR DELETE ON payroll_runs
            FOR EACH ROW
            EXECUTE FUNCTION prevent_approved_payroll_runs_mutation();

            CREATE OR REPLACE FUNCTION prevent_posted_payroll_disbursements_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.status = 'posted' THEN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'payroll_disbursements row #% (status posted) is immutable and cannot be deleted.', OLD.id
                            USING ERRCODE = 'P0001';
                    END IF;

                    -- Allow only linking an unreconciled bank mutation (NULL -> NOT NULL)
                    IF NEW.organization_id = OLD.organization_id
                       AND NEW.disbursement_number = OLD.disbursement_number
                       AND NEW.payroll_run_id = OLD.payroll_run_id
                       AND NEW.bank_account_id = OLD.bank_account_id
                       AND NEW.disbursement_date = OLD.disbursement_date
                       AND NEW.payment_method = OLD.payment_method
                       AND NEW.total_amount = OLD.total_amount
                       AND NEW.status = OLD.status
                       AND NEW.journal_entry_id IS NOT DISTINCT FROM OLD.journal_entry_id
                       AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                       AND NEW.approved_by IS NOT DISTINCT FROM OLD.approved_by
                       AND OLD.matched_business_transaction_id IS NULL
                       AND NEW.matched_business_transaction_id IS NOT NULL
                    THEN
                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION 'payroll_disbursements row #% (status posted) is immutable.', OLD.id
                        USING ERRCODE = 'P0001';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_payroll_disbursements_posted_immutable
            BEFORE UPDATE OR DELETE ON payroll_disbursements
            FOR EACH ROW
            EXECUTE FUNCTION prevent_posted_payroll_disbursements_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_payroll_disbursements_posted_immutable ON payroll_disbursements;
            DROP FUNCTION IF EXISTS prevent_posted_payroll_disbursements_mutation();

            DROP TRIGGER IF EXISTS trg_payroll_runs_approved_immutable ON payroll_runs;
            DROP FUNCTION IF EXISTS prevent_approved_payroll_runs_mutation();

            DROP TRIGGER IF EXISTS trg_attendance_records_locked_immutable ON attendance_records;
            DROP FUNCTION IF EXISTS prevent_locked_attendance_records_mutation();
        SQL);
    }
};
