# Implementation Report — Phase 20.6: Allocation Policy Engine, Full-Settlement Gate & 5-Model Rule Engine

**Project:** Sistem Keuangan LP Ma'arif NU PCNU Cilacap  
**Subphase:** `P20.6` — Allocation Policy Engine & Rule Settlement Gate  
**Status:** `DONE` (Verified)  
**Date:** 2026-12-26

---

## 1. Executive Summary

Subphase `P20.6` mengimplementasikan **Allocation Policy Engine** yang menegakkan aturan bisnis forensik bahwa persentase maupun tarif per siswa/unit alokasi bersifat **period-effective (berbasis Tahun Ajaran dan tanggal efektif)**, mendukung **5 model kalkulasi alokasi** (`Model A` s.d. `Model E`) dengan `BCMath` presisi tinggi tanpa float, serta menerapkan **Full-Settlement Gate** pada pencairan hak alokasi (`FundRealizationService`) sekaligus melepaskan gate secara otomatis ketika piutang mencapai status `PAID` di `PaymentAllocationEngine`.

---

## 2. Deliverables & Perubahan Kode

### 2.1 Database Migration (Applied to Both PostgreSQL DBs)
- [`2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php`](file:///d:/apss-source/Keuangan%20maarif/backend/database/migrations/2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php)
  - Tabel `allocation_policies` (tenant-scoped, `academic_year`, `effective_from`, `effective_to`, `source_type`, `allocation_model`, `calculation_basis`, `requires_full_settlement`, `allow_supplier_advance`, `status`, strict Maker != Checker check constraint `chk_alloc_pol_sod`).
  - Tabel `allocation_policy_rules` (`layer_level`, `grade_band`, `recipient_code`, `recipient_name`, `is_supplier_advance_eligible`, `rate_mode` `fixed_per_unit`/`percentage`, `rate_value DECIMAL(18,4)`, `target_fund_id`, `target_account_id`).
  - Tabel `allocation_entitlements` (hak per penerima/batch/piutang, `entitled_amount DECIMAL(18,2)`, `disbursed_amount DECIMAL(18,2)`, `settlement_gate_status`: `waiting_settlement`, `eligible`, `advance_paid`, `partially_disbursed`, `disbursed`, `cancelled`).
  - Kolom nullable `allocation_entitlement_id` pada `fund_realizations` dengan FK ke `allocation_entitlements`.

### 2.2 Domain Layer (`App\Domain\Fund` & `App\Domain\Receivable`)
- [`AllocationModel.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Enums/AllocationModel.php): Enum 5 model alokasi (`per_unit_tariff`, `gross_revenue_percent`, `sub_allocation_internal`, `supplier_discount_cashback`, `commercial_margin`).
- [`AllocationFullSettlementRequiredException.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Exceptions/AllocationFullSettlementRequiredException.php): Domain exception saat pencairan internal diblokir karena piutang terkait belum `PAID`.
- [`AllocationPolicy.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Models/AllocationPolicy.php), [`AllocationPolicyRule.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Models/AllocationPolicyRule.php), [`AllocationEntitlement.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Models/AllocationEntitlement.php): Model dengan cast `decimal:2` / `decimal:4` dan relasi multi-tenant.
- [`AllocationPolicyService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/AllocationPolicyService.php): Workflow Maker-Checker (`createDraft`, `submit`, `approve`, `reject`) dengan `lockForUpdate()`, anti self-approval (`DEC-002`), dan `resolveEffectivePolicy()` berbasis `effective_from`/`effective_to`.
- [`AllocationCalculationService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/AllocationCalculationService.php): Engine kalkulasi `BCMath` murni untuk seluruh 5 model dan `accrueEntitlements()` dengan penentuan otomatis gate awal (`advance_eligible` -> `eligible`, lainnya -> `waiting_settlement` jika ada `receivable_id` belum lunas).
- [`FundRealization.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Models/FundRealization.php) & [`FundRealizationService.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Fund/Services/FundRealizationService.php): Penambahan `assertEntitlementSettlementGate()` saat draft/approve pencairan serta pelacakan `disbursed_amount` dan transisi status entitlement (`advance_paid` / `partially_disbursed` / `disbursed`).
- [`PaymentAllocationEngine.php`](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Receivable/Services/PaymentAllocationEngine.php): Hook `releaseGatesForPaidReceivable()` ketika `Receivable` mencapai status `InvoiceStatus::PAID`.

---

## 3. Verifikasi & Bukti Uji

1. **Dual PostgreSQL Migrations (`maarif_keuangan` & `maarif_keuangan_test`):**
   - Migrasi `2026_12_20_100300_create_allocation_policy_engine_tables_for_p206` telah dieksekusi pada kedua database PostgreSQL 16.11.
2. **Targeted PHPUnit Suite:**
   - Command: `cd backend; php artisan test tests/Feature/P20_6_AllocationPolicyEngineTest.php tests/Feature/FundRealizationLifecycleTest.php`
   - Result: **7/7 PASS (82 assertions, 0 failures, 0 skipped, 14.07s)** — menguji resolusi periode efektif (`2025/2026` vs `2026/2027`), seluruh 5 model kalkulasi alokasi, supplier advance sebelum LUNAS, pemblokiran penerima internal sebelum LUNAS (`AllocationFullSettlementRequiredException`), pelepasan otomatis saat invoice menjadi `PAID`, serta regresi lifecycle realisasi dana eksisting.
3. **Laravel Pint PSR-12:**
   - Command: `./vendor/bin/pint --test tests/Feature/P20_6_AllocationPolicyEngineTest.php app/Domain/Fund/ app/Domain/Receivable/Services/PaymentAllocationEngine.php database/migrations/2026_12_20_100300_create_allocation_policy_engine_tables_for_p206.php`
   - Result: **PASS**.
