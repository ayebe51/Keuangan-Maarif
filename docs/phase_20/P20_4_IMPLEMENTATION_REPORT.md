# P20.4 — LAPORAN AKTIVITAS YAYASAN ISAK 35 IMPLEMENTATION REPORT

> **Subfase:** `P20.4` (Track P0)  
> **Status:** **PASS**

---

## 1. Tujuan & Implementasi

Menghadirkan laporan resmi ke-13 yaitu **Laporan Aktivitas Yayasan (ISAK 35)** (`activity-statement`) agar pendapatan (`4xxx`), beban (`5xxx`), **Surplus / (Defisit)**, serta rekonsiliasi **Aset Neto (`3100`/`3200`)** tersaji eksplisit sebagai entitas nonlaba (ISAK 35), terpisah dari Neraca dan bebas dari terminologi komersial.

### Perubahan Backend
- [ActivityStatementReportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/ActivityStatementReportService.php): Layanan read-only pure `BCMath` lewat `GlReportQueryHelper`.
- [ReportType.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Enums/ReportType.php): Menambahkan `case ACTIVITY_STATEMENT = 'activity-statement'`.
- [ReportController.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Http/Controllers/Api/ReportController.php) & [api.php](file:///d:/apss-source/Keuangan%20maarif/backend/routes/api.php): Endpoint `GET /api/v1/reports/activity-statement`.
- [ReportExportService.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/Export/ReportExportService.php) & [OfficialTabularReportFormatter.php](file:///d:/apss-source/Keuangan%20maarif/backend/app/Domain/Report/Services/Export/OfficialTabularReportFormatter.php): Mendukung penuh ekspor **PDF & XLSX** dan menyelaraskan label *Aset Neto (ISAK 35)* pada Neraca.
- [P20_4_ActivityStatementIsak35Test.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/P20_4_ActivityStatementIsak35Test.php) & [ReportExportEngineTest.php](file:///d:/apss-source/Keuangan%20maarif/backend/tests/Feature/ReportExportEngineTest.php).

### Perubahan Frontend
- [reports.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/types/reports.ts), [endpoints.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/endpoints.ts), [reportsApi.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/src/services/reportsApi.ts), [ReportsView.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/views/reports/ReportsView.vue), [SystemPreferencesPanel.vue](file:///d:/apss-source/Keuangan%20maarif/frontend/src/components/settings/SystemPreferencesPanel.vue), dan [p12_6ReconciliationsAndReports.spec.ts](file:///d:/apss-source/Keuangan%20maarif/frontend/tests/components/p12_6ReconciliationsAndReports.spec.ts).

---

## 2. Hasil Verifikasi

- **Backend PHPUnit (`ReportExportEngineTest`, `P20_4_ActivityStatementIsak35Test`, `ReportCoreFoundationAndRemediationTest`):** **6/6 PASS** (`343` assertions), menguji seluruh 13 `ReportType` (`26` ekspor PDF & XLSX).
- **Laravel Pint PSR-12:** **PASS**.
- **Frontend `npm run typecheck` (`vue-tsc --noEmit`):** **0 errors**.
- **Frontend Vitest (`p12_6ReconciliationsAndReports.spec.ts`):** **3/3 PASS**.
