<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Organization\Models\Organization;
use App\Domain\Payroll\Models\AttendanceShift;
use Illuminate\Database\Seeder;

class AttendanceShiftSeeder extends Seeder
{
    public const DEFAULT_SHIFT_CODE = 'SHIFT-REGULER';

    public function run(): void
    {
        foreach (Organization::all() as $org) {
            $this->seedForOrganization($org);
        }
    }

    public function seedForOrganization(Organization $org): AttendanceShift
    {
        return AttendanceShift::withoutGlobalScopes()->firstOrCreate(
            [
                'organization_id' => $org->id,
                'code' => self::DEFAULT_SHIFT_CODE,
            ],
            [
                'name' => "Jam Kerja Reguler LP Ma'arif",
                'timezone' => 'Asia/Jakarta',
                'work_start_time' => '07:30',
                'work_end_time' => '16:00',
                'late_grace_minutes' => 10,
                'scan_cooldown_minutes' => 5,
                'min_checkout_minutes_after_checkin' => 30,
                'is_default' => true,
                'is_active' => true,
            ]
        );
    }
}
