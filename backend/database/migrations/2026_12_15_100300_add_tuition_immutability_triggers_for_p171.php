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
            CREATE OR REPLACE FUNCTION prevent_locked_school_student_enrollments_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.status = 'locked' THEN
                    RAISE EXCEPTION 'school_student_enrollments row #% (status locked) is immutable (operation % rejected).', OLD.id, TG_OP
                        USING ERRCODE = 'P0001';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_school_student_enrollments_locked_immutable
            BEFORE UPDATE OR DELETE ON school_student_enrollments
            FOR EACH ROW
            EXECUTE FUNCTION prevent_locked_school_student_enrollments_mutation();

            CREATE OR REPLACE FUNCTION prevent_issued_tuition_billing_batches_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.status = 'issued' THEN
                    RAISE EXCEPTION 'tuition_billing_batches row #% (status issued) is immutable (operation % rejected).', OLD.id, TG_OP
                        USING ERRCODE = 'P0001';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_tuition_billing_batches_issued_immutable
            BEFORE UPDATE OR DELETE ON tuition_billing_batches
            FOR EACH ROW
            EXECUTE FUNCTION prevent_issued_tuition_billing_batches_mutation();

            CREATE OR REPLACE FUNCTION prevent_issued_tuition_billing_batch_items_mutation()
            RETURNS trigger AS $$
            DECLARE
                v_status VARCHAR(30);
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT status INTO v_status FROM tuition_billing_batches WHERE id = OLD.batch_id;
                    IF v_status = 'issued' THEN
                        RAISE EXCEPTION 'tuition_billing_batch_items for issued batch #% are immutable (operation % rejected).', OLD.batch_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT status INTO v_status FROM tuition_billing_batches WHERE id = NEW.batch_id;
                    IF v_status = 'issued' THEN
                        RAISE EXCEPTION 'tuition_billing_batch_items for issued batch #% are immutable (operation % rejected).', NEW.batch_id, TG_OP
                            USING ERRCODE = 'P0001';
                    END IF;
                    RETURN NEW;
                END IF;

                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_tuition_billing_batch_items_issued_immutable
            BEFORE INSERT OR UPDATE OR DELETE ON tuition_billing_batch_items
            FOR EACH ROW
            EXECUTE FUNCTION prevent_issued_tuition_billing_batch_items_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_tuition_billing_batch_items_issued_immutable ON tuition_billing_batch_items;
            DROP FUNCTION IF EXISTS prevent_issued_tuition_billing_batch_items_mutation();

            DROP TRIGGER IF EXISTS trg_tuition_billing_batches_issued_immutable ON tuition_billing_batches;
            DROP FUNCTION IF EXISTS prevent_issued_tuition_billing_batches_mutation();

            DROP TRIGGER IF EXISTS trg_school_student_enrollments_locked_immutable ON school_student_enrollments;
            DROP FUNCTION IF EXISTS prevent_locked_school_student_enrollments_mutation();
        SQL);
    }
};
