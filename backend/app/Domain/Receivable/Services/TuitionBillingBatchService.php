<?php

namespace App\Domain\Receivable\Services;

use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Exceptions\CrossTenantViolationException;
use App\Domain\Organization\Services\TenantContext;
use App\Domain\Receivable\DTOs\CreateInvoiceDTO;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\EnrollmentStatus;
use App\Domain\Receivable\Enums\InvoiceStatus;
use App\Domain\Receivable\Enums\ReceivableType;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TuitionBillingBatchStatus;
use App\Domain\Receivable\Exceptions\DuplicateTuitionBillingException;
use App\Domain\Receivable\Exceptions\TuitionBatchSelfApprovalException;
use App\Domain\Receivable\Models\AcademicYear;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\Receivable;
use App\Domain\Receivable\Models\SchoolProfile;
use App\Domain\Receivable\Models\SchoolStudentEnrollment;
use App\Domain\Receivable\Models\TuitionBillingBatch;
use App\Domain\Receivable\Models\TuitionBillingBatchItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Orchestrates idempotent monthly/semester tuition batch generation and Maker-Checker
 * issuance onto Phase 8 Receivables Subledger (Dr 1210 / Cr 4100 via InvoiceService & JournalPostingService).
 */
class TuitionBillingBatchService
{
    public function __construct(
        protected FiscalPeriodService $fiscalPeriodService,
        protected TariffService $tariffService,
        protected InvoiceService $invoiceService
    ) {}

    public function list(int $organizationId, array $filters = []): Builder
    {
        $this->ensureTenantAccess($organizationId);

        $query = TuitionBillingBatch::withoutGlobalScopes()
            ->with(['academicYear:id,code,name', 'fiscalPeriod:id,code,name', 'creator:id,name', 'approver:id,name'])
            ->where('organization_id', $organizationId);

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['semester'])) {
            $query->where('semester', (int) $filters['semester']);
        }
        if (! empty($filters['billing_period'])) {
            $query->where('billing_period', trim((string) $filters['billing_period']));
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query->orderByDesc('id');
    }

    /**
     * Simulates batch generation without mutating database state.
     *
     * @return array<string, mixed>
     */
    public function preview(int $organizationId, array $data): array
    {
        $this->ensureTenantAccess($organizationId);

        $academicYearId = (int) ($data['academic_year_id'] ?? 0);
        $semester = (int) ($data['semester'] ?? 0);
        $billingPeriod = trim((string) ($data['billing_period'] ?? ''));
        $levelFilter = SchoolLevel::fromString((string) ($data['school_level_filter'] ?? SchoolLevel::ALL->value));
        $issueDate = (string) ($data['issue_date'] ?? now()->format('Y-m-d'));

        if (! in_array($semester, [1, 2], true)) {
            throw new InvalidArgumentException("Semester wajib 1 atau 2, diberikan: {$semester}.");
        }
        if (preg_match('/^\d{4}-\d{2}$/', $billingPeriod) !== 1) {
            throw new InvalidArgumentException("Format billing_period harus YYYY-MM, diberikan: '{$billingPeriod}'.");
        }

        $academicYear = app(AcademicYearService::class)->ensureOpenForBilling($organizationId, $academicYearId);

        $billingType = $this->resolveTuitionBillingType($organizationId);

        $profilesQuery = SchoolProfile::withoutGlobalScopes()
            ->with(['counterparty:id,code,name,is_active'])
            ->where('organization_id', $organizationId)
            ->where('is_active', true);

        if ($levelFilter !== SchoolLevel::ALL) {
            $profilesQuery->where('school_level', $levelFilter->value);
        }

        $profiles = $profilesQuery->orderBy('school_level')->orderBy('counterparty_id')->get();
        $counterpartyIds = $profiles->pluck('counterparty_id')->all();

        $enrollments = empty($counterpartyIds) ? collect() : SchoolStudentEnrollment::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('academic_year_id', $academicYear->id)
            ->where('semester', $semester)
            ->whereIn('counterparty_id', $counterpartyIds)
            ->get()
            ->keyBy('counterparty_id');

        $alreadyBilledIds = $this->findAlreadyBilledCounterpartyIds($organizationId, $billingType->id, $billingPeriod);

        $items = [];
        $missingEnrollments = [];
        $billableSchools = 0;
        $skippedZero = 0;
        $skippedAlreadyBilled = 0;
        $totalStudents = 0;
        $totalAmount = '0.00';

        foreach ($profiles as $profile) {
            $cpId = (int) $profile->counterparty_id;
            if (! $profile->counterparty || ! $profile->counterparty->is_active) {
                continue;
            }

            /** @var ?SchoolStudentEnrollment $enrollment */
            $enrollment = $enrollments->get($cpId);
            if (! $enrollment || ! in_array($enrollment->status, [EnrollmentStatus::APPROVED, EnrollmentStatus::LOCKED], true)) {
                $missingEnrollments[] = [
                    'counterparty_id' => $cpId,
                    'name' => $profile->counterparty->name,
                    'school_level' => $profile->school_level->value,
                    'enrollment_status' => $enrollment?->status->value ?? 'missing',
                ];

                continue;
            }

            if (isset($alreadyBilledIds[$cpId])) {
                $skippedAlreadyBilled++;
                $items[] = [
                    'counterparty_id' => $cpId,
                    'counterparty_name' => $profile->counterparty->name,
                    'school_level' => $profile->school_level->value,
                    'affiliation_status' => $profile->affiliation_status->value,
                    'enrollment_id' => $enrollment->id,
                    'tariff_version_id' => null,
                    'student_count' => (int) $enrollment->total_students,
                    'unit_tariff' => '0.00',
                    'computed_amount' => '0.00',
                    'status' => 'skipped',
                    'skip_reason' => 'ALREADY_BILLED',
                ];

                continue;
            }

            $studentCount = (int) $enrollment->total_students;
            if ($studentCount <= 0) {
                $skippedZero++;
                $items[] = [
                    'counterparty_id' => $cpId,
                    'counterparty_name' => $profile->counterparty->name,
                    'school_level' => $profile->school_level->value,
                    'affiliation_status' => $profile->affiliation_status->value,
                    'enrollment_id' => $enrollment->id,
                    'tariff_version_id' => null,
                    'student_count' => 0,
                    'unit_tariff' => '0.00',
                    'computed_amount' => '0.00',
                    'status' => 'skipped',
                    'skip_reason' => 'ZERO_STUDENTS',
                ];

                continue;
            }

            $tariff = $this->tariffService->resolveApplicableTariffOrFail(
                $organizationId,
                $billingType->id,
                $profile->school_level,
                $issueDate,
                $profile->affiliation_status
            );

            $unitTariff = (string) $tariff->amount;
            $computedAmount = bcmul((string) $studentCount, $unitTariff, 2);

            $billableSchools++;
            $totalStudents += $studentCount;
            $totalAmount = bcadd($totalAmount, $computedAmount, 2);

            $items[] = [
                'counterparty_id' => $cpId,
                'counterparty_name' => $profile->counterparty->name,
                'school_level' => $profile->school_level->value,
                'affiliation_status' => $profile->affiliation_status->value,
                'enrollment_id' => $enrollment->id,
                'tariff_version_id' => $tariff->id,
                'student_count' => $studentCount,
                'unit_tariff' => $unitTariff,
                'computed_amount' => $computedAmount,
                'status' => 'pending',
                'skip_reason' => null,
            ];
        }

        return [
            'academic_year_id' => $academicYear->id,
            'academic_year_code' => $academicYear->code,
            'semester' => $semester,
            'billing_period' => $billingPeriod,
            'school_level_filter' => $levelFilter->value,
            'issue_date' => $issueDate,
            'billing_type_id' => $billingType->id,
            'total_schools' => $billableSchools,
            'skipped_zero_students' => $skippedZero,
            'skipped_already_billed' => $skippedAlreadyBilled,
            'missing_enrollments_count' => count($missingEnrollments),
            'missing_enrollments' => $missingEnrollments,
            'total_students' => $totalStudents,
            'total_amount' => $totalAmount,
            'items' => $items,
        ];
    }

    public function createDraft(int $organizationId, array $data, User $maker): TuitionBillingBatch
    {
        return DB::transaction(function () use ($organizationId, $data, $maker) {
            $this->ensureTenantAccess($organizationId);

            $issueDate = (string) ($data['issue_date'] ?? now()->format('Y-m-d'));
            $dueDate = (string) ($data['due_date'] ?? Carbon::parse($issueDate)->endOfMonth()->format('Y-m-d'));

            if ($dueDate < $issueDate) {
                throw new InvalidArgumentException("Tanggal jatuh tempo ({$dueDate}) tidak boleh lebih awal dari tanggal terbit ({$issueDate}).");
            }

            $fiscalPeriod = $this->fiscalPeriodService->ensureDateInOpenPeriod($issueDate, $organizationId, lockForUpdate: true);
            $preview = $this->preview($organizationId, array_merge($data, ['issue_date' => $issueDate]));
            app(AcademicYearService::class)->ensureOpenForBilling($organizationId, (int) $preview['academic_year_id'], lockForUpdate: true);

            $allowPartialAlreadyBilled = array_key_exists('skip_already_billed', $data)
                ? (bool) $data['skip_already_billed']
                : true;

            if (! $allowPartialAlreadyBilled && $preview['skipped_already_billed'] > 0) {
                throw new DuplicateTuitionBillingException(
                    "Terdapat {$preview['skipped_already_billed']} madrasah yang sudah memiliki tagihan Iuran Siswa pada periode {$preview['billing_period']}."
                );
            }

            if ($preview['total_schools'] <= 0 || bccomp((string) $preview['total_amount'], '0.00', 2) <= 0) {
                throw new InvalidArgumentException(
                    "Tidak ada madrasah yang dapat ditagihkan pada periode {$preview['billing_period']} (semua sudah tertagih, siswa 0, atau data siswa belum disetujui)."
                );
            }

            $batchNumber = $this->allocateBatchNumber($organizationId, $preview['billing_period']);

            $batch = TuitionBillingBatch::create([
                'organization_id' => $organizationId,
                'batch_number' => $batchNumber,
                'academic_year_id' => $preview['academic_year_id'],
                'semester' => $preview['semester'],
                'billing_period' => $preview['billing_period'],
                'school_level_filter' => $preview['school_level_filter'],
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'fiscal_period_id' => $fiscalPeriod->id,
                'total_schools' => $preview['total_schools'],
                'total_students' => $preview['total_students'],
                'total_amount' => $preview['total_amount'],
                'status' => TuitionBillingBatchStatus::DRAFT->value,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $maker->id,
            ]);

            foreach ($preview['items'] as $item) {
                TuitionBillingBatchItem::create([
                    'organization_id' => $organizationId,
                    'batch_id' => $batch->id,
                    'counterparty_id' => $item['counterparty_id'],
                    'enrollment_id' => $item['enrollment_id'],
                    'tariff_version_id' => $item['tariff_version_id'],
                    'student_count' => $item['student_count'],
                    'unit_tariff' => $item['unit_tariff'],
                    'computed_amount' => $item['computed_amount'],
                    'status' => $item['status'],
                    'skip_reason' => $item['skip_reason'],
                ]);
            }

            AuditService::log(
                action: 'TUITION_BATCH_CREATED',
                modelType: TuitionBillingBatch::class,
                modelId: $batch->id,
                newValues: $batch->toArray(),
                notes: "Draft batch tagihan {$batchNumber} ({$preview['billing_period']}) dibuat: {$preview['total_schools']} madrasah, {$preview['total_students']} siswa, Rp {$preview['total_amount']}",
                userId: $maker->id,
                organizationId: $organizationId
            );

            return $batch->fresh(['items.counterparty', 'academicYear', 'fiscalPeriod', 'creator']);
        });
    }

    public function submitForApproval(TuitionBillingBatch $batch, User $maker): TuitionBillingBatch
    {
        return DB::transaction(function () use ($batch, $maker) {
            $this->ensureTenantAccess($batch->organization_id);

            $locked = TuitionBillingBatch::withoutGlobalScopes()
                ->where('id', $batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== TuitionBillingBatchStatus::DRAFT) {
                throw new InvalidArgumentException("Hanya batch berstatus DRAFT yang dapat diajukan. Status saat ini: {$locked->status->value}.");
            }

            app(AcademicYearService::class)->ensureOpenForBilling((int) $locked->organization_id, (int) $locked->academic_year_id, lockForUpdate: true);

            $oldValues = $locked->toArray();
            $locked->status = TuitionBillingBatchStatus::PENDING_APPROVAL;
            $locked->save();

            AuditService::log(
                action: 'TUITION_BATCH_SUBMITTED',
                modelType: TuitionBillingBatch::class,
                modelId: $locked->id,
                oldValues: $oldValues,
                newValues: $locked->fresh()->toArray(),
                notes: "Batch tagihan {$locked->batch_number} diajukan untuk persetujuan oleh User #{$maker->id}",
                userId: $maker->id,
                organizationId: $locked->organization_id
            );

            return $locked->fresh(['items.counterparty', 'academicYear', 'fiscalPeriod', 'creator']);
        });
    }

    public function approveAndIssue(TuitionBillingBatch $batch, User $checker): TuitionBillingBatch
    {
        return DB::transaction(function () use ($batch, $checker) {
            $orgId = (int) $batch->organization_id;
            $this->ensureTenantAccess($orgId);

            // Canonical Lock Order 1: Lock FiscalPeriod first against TOCTOU & closePeriod race
            $this->fiscalPeriodService->ensureDateInOpenPeriod(
                $batch->issue_date->format('Y-m-d'),
                $orgId,
                lockForUpdate: true
            );

            // Canonical Lock Order 2: Lock Batch & AcademicYear
            $locked = TuitionBillingBatch::withoutGlobalScopes()
                ->where('id', $batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            app(AcademicYearService::class)->ensureOpenForBilling($orgId, (int) $locked->academic_year_id, lockForUpdate: true);

            if (! in_array($locked->status, [TuitionBillingBatchStatus::DRAFT, TuitionBillingBatchStatus::PENDING_APPROVAL], true)) {
                throw new InvalidArgumentException("Batch {$locked->batch_number} tidak dapat disetujui pada status {$locked->status->value}.");
            }

            // Strict Maker-Checker (DEC-002): ZERO bypass even for SUPER_ADMIN
            if ($locked->created_by !== null && (int) $locked->created_by === (int) $checker->id) {
                throw new TuitionBatchSelfApprovalException(
                    "Prinsip Maker-Checker (DEC-002): Pembuat batch {$locked->batch_number} (User #{$locked->created_by}) tidak boleh menyetujui/menerbitkan batch sendiri."
                );
            }

            $billingType = $this->resolveTuitionBillingType($orgId);
            $makerUser = $locked->created_by ? User::find($locked->created_by) : null;
            if (! $makerUser) {
                throw new InvalidArgumentException("Maker pembuat batch {$locked->batch_number} tidak ditemukan.");
            }

            $items = TuitionBillingBatchItem::withoutGlobalScopes()
                ->with(['counterparty.schoolProfile', 'enrollment'])
                ->where('organization_id', $orgId)
                ->where('batch_id', $locked->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $billableItems = $items->filter(fn (TuitionBillingBatchItem $it) => $it->status !== 'skipped' && $it->student_count > 0);
            if ($billableItems->isEmpty()) {
                throw new InvalidArgumentException("Batch {$locked->batch_number} tidak memiliki item madrasah yang layak diterbitkan.");
            }

            // Re-verify anti-double-billing under lock
            $alreadyBilledIds = $this->findAlreadyBilledCounterpartyIds($orgId, $billingType->id, $locked->billing_period);

            // Canonical Lock Order 3: Lock referenced enrollments and mark LOCKED
            $enrollmentIds = $billableItems->pluck('enrollment_id')->unique()->values()->all();
            $lockedEnrollments = SchoolStudentEnrollment::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->whereIn('id', $enrollmentIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($lockedEnrollments as $enrollment) {
                if (! in_array($enrollment->status, [EnrollmentStatus::APPROVED, EnrollmentStatus::LOCKED], true)) {
                    throw new InvalidArgumentException("Data siswa #{$enrollment->id} belum berstatus APPROVED.");
                }
                if ($enrollment->status === EnrollmentStatus::APPROVED) {
                    $enrollment->status = EnrollmentStatus::LOCKED;
                    $enrollment->locked_at = now();
                    $enrollment->save();
                }
            }

            $issueDateStr = $locked->issue_date->format('Y-m-d');
            $dueDateStr = $locked->due_date->format('Y-m-d');

            foreach ($billableItems as $item) {
                $cpId = (int) $item->counterparty_id;
                if (isset($alreadyBilledIds[$cpId])) {
                    $schoolName = $item->counterparty?->name ?? "#{$cpId}";
                    throw new DuplicateTuitionBillingException(
                        "Konflik double-billing: {$schoolName} sudah memiliki tagihan Iuran Siswa aktif untuk periode {$locked->billing_period}."
                    );
                }

                $profile = $item->counterparty?->schoolProfile;
                $levelLabel = $profile?->school_level?->value ?? 'MADRASAH';
                $affLabel = $profile?->affiliation_status instanceof AffiliationStatus
                    ? ucfirst($profile->affiliation_status->value)
                    : 'Murni';

                // Draft created under original batch Maker so InvoiceService & JournalPostingService enforce DEC-002 cleanly
                $dto = CreateInvoiceDTO::fromArray([
                    'counterparty_id' => $cpId,
                    'receivable_type' => ReceivableType::SCHOOL_FEE->value,
                    'billing_period' => $locked->billing_period,
                    'issue_date' => $issueDateStr,
                    'due_date' => $dueDateStr,
                    'discount_amount' => '0.00',
                    'description' => "Iuran Siswa {$locked->billing_period} ({$locked->batch_number}) — {$item->counterparty?->name}",
                    'items' => [
                        [
                            'billing_type_id' => $billingType->id,
                            'tariff_version_id' => $item->tariff_version_id,
                            'item_name' => "Iuran Siswa {$levelLabel} ({$affLabel}) {$locked->billing_period}",
                            'quantity' => (int) $item->student_count,
                            'unit_price' => (string) $item->unit_tariff,
                        ],
                    ],
                ], $orgId);

                $receivable = $this->invoiceService->createDraft($dto, $makerUser);
                $receivable = $this->invoiceService->submitForApproval($receivable, $makerUser);
                $receivable = $this->invoiceService->approve($receivable, $checker);
                $receivable = $this->invoiceService->issue($receivable, $checker);

                $item->receivable_id = $receivable->id;
                $item->status = 'issued';
                $item->save();

                $alreadyBilledIds[$cpId] = (int) $receivable->id;
            }

            $oldValues = $locked->toArray();
            $locked->status = TuitionBillingBatchStatus::ISSUED;
            $locked->approved_by = $checker->id;
            $locked->approved_at = now();
            $locked->issued_at = now();
            $locked->save();

            AuditService::log(
                action: 'TUITION_BATCH_ISSUED',
                modelType: TuitionBillingBatch::class,
                modelId: $locked->id,
                oldValues: $oldValues,
                newValues: $locked->fresh()->toArray(),
                notes: "Batch tagihan {$locked->batch_number} disetujui & diterbitkan oleh Checker User #{$checker->id} ({$billableItems->count()} invoice, Rp {$locked->total_amount})",
                userId: $checker->id,
                organizationId: $orgId
            );

            return $locked->fresh(['items.counterparty', 'items.receivable', 'academicYear', 'fiscalPeriod', 'creator', 'approver']);
        });
    }

    public function cancel(TuitionBillingBatch $batch, User $actor, string $reason): TuitionBillingBatch
    {
        return DB::transaction(function () use ($batch, $actor, $reason) {
            $this->ensureTenantAccess($batch->organization_id);

            $locked = TuitionBillingBatch::withoutGlobalScopes()
                ->where('id', $batch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [TuitionBillingBatchStatus::DRAFT, TuitionBillingBatchStatus::PENDING_APPROVAL], true)) {
                throw new InvalidArgumentException(
                    "Batch {$locked->batch_number} berstatus {$locked->status->value} dan tidak dapat dibatalkan."
                );
            }

            $trimmedReason = trim($reason);
            if ($trimmedReason === '') {
                throw new InvalidArgumentException('Alasan pembatalan batch wajib diisi.');
            }

            $oldValues = $locked->toArray();
            $locked->status = TuitionBillingBatchStatus::CANCELLED;
            $locked->cancellation_reason = $trimmedReason;
            $locked->cancelled_by = $actor->id;
            $locked->cancelled_at = now();
            $locked->save();

            AuditService::log(
                action: 'TUITION_BATCH_CANCELLED',
                modelType: TuitionBillingBatch::class,
                modelId: $locked->id,
                oldValues: $oldValues,
                newValues: $locked->fresh()->toArray(),
                notes: "Batch tagihan {$locked->batch_number} dibatalkan oleh User #{$actor->id}: {$trimmedReason}",
                userId: $actor->id,
                organizationId: $locked->organization_id
            );

            return $locked->fresh(['academicYear', 'fiscalPeriod', 'creator', 'canceller']);
        });
    }

    private function resolveTuitionBillingType(int $organizationId): BillingType
    {
        $bt = BillingType::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', 'IURAN_SISWA')
            ->where('is_active', true)
            ->first();

        if (! $bt) {
            throw new InvalidArgumentException("Jenis tagihan kanonikal 'IURAN_SISWA' belum tersedia/aktif untuk organisasi #{$organizationId}.");
        }

        return $bt;
    }

    /**
     * @return array<int, int> map counterparty_id => receivable_id
     */
    private function findAlreadyBilledCounterpartyIds(int $organizationId, int $billingTypeId, string $billingPeriod): array
    {
        $rows = Receivable::withoutGlobalScopes()
            ->join('invoice_items', 'invoice_items.receivable_id', '=', 'receivables.id')
            ->where('receivables.organization_id', $organizationId)
            ->where('receivables.billing_period', $billingPeriod)
            ->where('invoice_items.billing_type_id', $billingTypeId)
            ->whereNotIn('receivables.status', [InvoiceStatus::CANCELLED->value, InvoiceStatus::REVERSED->value])
            ->select(['receivables.counterparty_id', 'receivables.id'])
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->counterparty_id] = (int) $row->id;
        }

        return $map;
    }

    private function allocateBatchNumber(int $organizationId, string $billingPeriod): string
    {
        $periodToken = str_replace('-', '/', $billingPeriod);
        $prefix = "TBB/{$organizationId}/{$periodToken}/";

        $latest = TuitionBillingBatch::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('batch_number', 'LIKE', "{$prefix}%")
            ->lockForUpdate()
            ->orderByDesc('batch_number')
            ->value('batch_number');

        $seq = 1;
        if ($latest) {
            $parts = explode('/', $latest);
            $seq = ((int) end($parts)) + 1;
        }

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function ensureTenantAccess(int $organizationId): void
    {
        if (TenantContext::hasTenant() && (int) TenantContext::getTenantId() !== $organizationId) {
            throw new CrossTenantViolationException(
                "Akses lintas tenant ditolak untuk batch tagihan organisasi #{$organizationId}."
            );
        }
    }
}
