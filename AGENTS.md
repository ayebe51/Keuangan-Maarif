# Project Agent Rules — Sistem Keuangan LP Ma'arif NU PCNU Cilacap

> Project-specific architecture invariants, technical gotchas, execution cadence, and Git policy for `ayebe51/Keuangan-Maarif` (Laravel 13, PHP 8.3, PostgreSQL 16.11).

## 1. Non-Negotiable Domain & Accounting Invariants
- **Single Accounting Core:** Route every GL mutation exclusively through `JournalPostingService` and link canonical records in `journal_entry_sources`. Build zero parallel/second GL engines.
- **Strict COA Control Isolation:**
  - `1210` (*Piutang Madrasah*): exclusive to Phase 8 Receivable Subledger (`SubledgerGlReconciliationService`).
  - `21xx` (`2110`, `2120`, etc.): exclusive to Phase 9 Fund Subledger (`FundGlReconciliationService`); direct manual journal creation via API is blocked (`AD-F05`).
  - `2200` (*Unapplied Cash / Titipan*): exclusive to Phase 7/8 `UnappliedCashHandler` and `CounterpartyCreditBalance`; never bind a `Fund` to `2200` or `1210`.
- **Permanent Out-of-Scope (`R14/L3`):** Exclude **`RINCIAN MAKMUR`** completely from schema, migrations, seeders, services, reports, and tests.
- **Strict Maker-Checker (`DEC-002`) & Zero Identity Spoofing:**
  - Block self-approval (`created_by === approved_by`) at both service and PostgreSQL CHECK levels with zero `SuperAdmin` bypass.
  - Automated posting paths must record `posted_by = NULL` / `approved_by = NULL` with `posted_by_rule_id = <rule_id>`.
- **Canonical Monetary Precision:** Use `DECIMAL(18,2)` + `BCMath` / `Money` value objects with zero `(float)`, `(double)`, or `floatval()` casts in monetary domain services.

## 2. Database & Testing Gotchas (PostgreSQL 16.11 + SQLite)
- **Dual Live PostgreSQL Databases:** Apply every new migration to both `maarif_keuangan` (primary) and `maarif_keuangan_test` (`PG_TEST_DATABASE`, dedicated test DB).
- **Live PostgreSQL Test Safety:** Live PG integration/concurrency tests may target ONLY `maarif_keuangan_test` (guarded by DB name verification), must roll back or clean up every temporary test organization/row in `tearDown()`, and must never leave triggers disabled or test artifacts committed.
- **Eloquent Money Casts:** Cast monetary model columns as `'decimal:2'` (never `'string'` or `'float'`) so SQLite in-memory tests and PostgreSQL 16.11 identically preserve 2-decimal precision.
- **TenantContext Isolation in PHPUnit:** Call `TenantContext::reset()` in both `setUp()` and `tearDown()` of every new Feature test to prevent static tenant leakage across test cases.
- **Period Close & Deadlock Discipline:** Lock `fiscal_periods` first (`FiscalPeriodService::ensureDateInOpenPeriod(..., lockForUpdate: true)`) before domain rows; `FiscalPeriodService::closePeriod()` enforces both Receivable (`1210`) and Fund (`21xx`) Subledger-to-GL tie-out gates.

## 3. Phased Delivery Cadence & Reference Pointers
- Execute each phase in strict subphase order:
  - `P{N}.0` (read-only): live baseline audit + planning docs under `docs/phase_{N}/`.
  - `P{N}.1`–`P{N}.7`: incremental implementation, targeted tests, Pint PSR-12, full `php artisan test` regression run, and `P{N}_{sub}_IMPLEMENTATION_REPORT.md` per subphase.
  - `P{N}.8`: Golden Gate end-to-end suite, 20-Risk Adversarial Security suite, live PostgreSQL 16.11 concurrency tests, `P{N}_8_GOLDEN_GATE_VERIFICATION_REPORT.md`, and `PHASE_{N}_FINAL_SIGN_OFF_REPORT.md`.
- **Authoritative Pointers (read on demand):**
  - Accounting policies & open decisions: `docs/decisions/OPEN_DECISIONS.md`
  - Latest completed phase sign-off: `docs/phase_9/PHASE_9_FINAL_SIGN_OFF_REPORT.md` (baseline `714/714 PASS`, 51 migrations)

## 4. Git Commit & Push Policy

Follow these rules strictly whenever committing or pushing changes in this repository:

### 4.1 Authorization & Pre-Commit Quality Gate
- Commit and push ONLY after explicit user instruction.
- Before committing, verify all gates pass:
  - Full automated test suite green (`cd backend && php artisan test`, 0 failures/errors/skipped).
  - Laravel Pint PSR-12 passes on all touched PHP files (`./vendor/bin/pint --test`).
  - Zero `(float)`, `(double)`, or `floatval()` casts in monetary domain services (`BCMath` / `Money` only).
  - Live PostgreSQL test database (`maarif_keuangan_test`) contains zero leftover temporary test organizations or artifacts.

### 4.2 Granular Conventional Commit Structure
- Split work into logical, sequential commits per subphase (`P{N}.0` → `P{N}.8`) instead of a single monolithic commit.
- Group each subphase by layer in order:
  1. `docs(phase_{N}): ...` — baseline audit, planning docs, subphase reports, and final sign-off.
  2. `feat(database): ...` — migrations, constraints, indexes, and seeders.
  3. `feat(<domain>): ...` / `feat(accounting): ...` / `feat(api): ...` — enums, exceptions, models, services, coordinators, controllers, and routes.
  4. `test(<domain>): ...` / `test(security): ...` / `test(postgresql): ...` — feature tests, adversarial security suites, and live PostgreSQL concurrency tests.

### 4.3 Chronological Commit Dates & Cadence
- Inspect the latest commit timestamp first: `git log -n 1 --format="%ai"`.
- Continue monotonically from the day after the latest commit (`GIT_AUTHOR_DATE` and `GIT_COMMITTER_DATE` set identically).
- Schedule **2–4 commits per working day** within WIB business hours (`09:45`–`16:45 +0700`).
- **Skip Sundays** (move directly from Saturday to Monday).

### 4.4 Identity, Verification & Push
- Preserve the repository's configured local git identity (`git config user.name` / `user.email`).
- Verify `git status --short` is completely clean (zero untracked temporary/scratch files) after the final commit.
- Push to GitHub using standard `git push origin main` (never force-push).
