<?php

namespace App\Domain\Migration\Support;

/**
 * Canonical verified dataset extracted verbatim from the official July 2026 workbook
 * (8 in-scope sheets; permanently excludes out-of-scope 9th sheet per R14/L3).
 */
final class Juli2026GoldenWorkbookData
{
    public const PERIOD_CODE = '2026-07';

    public const PERIOD_NAME = 'Juli 2026';

    public const PERIOD_START = '2026-07-01';

    public const PERIOD_END = '2026-07-31';

    /**
     * @return array<string, mixed>
     */
    public static function openingBalance(): array
    {
        return [
            'as_of' => '2026-07-01',
            'cash' => '68985967.00',
            'bank_accounts' => [
                '1103' => ['name' => 'BRI Tabungan 538', 'account_number' => '0106-01-000538-53-8', 'balance' => '806408954.80'],
                '1104' => ['name' => 'BRI Giro 304', 'account_number' => '0106-01-000304-30-0', 'balance' => '504040556.00'],
                '1105' => ['name' => 'BRI Giro 308', 'account_number' => '0106-01-000308-30-8', 'balance' => '101955926.20'],
            ],
            'receivables_pre_briva_mi' => [
                ['row' => 10, 'label' => 'Piutang PTS II MI 2016/2017', 'legacy_code' => '1215', 'amount' => '15316000.00'],
                ['row' => 11, 'label' => 'Piutang UKK MI 2016/2017', 'legacy_code' => '1217', 'amount' => '24055100.00'],
                ['row' => 12, 'label' => 'Piutang UM ke NUan MI 2016/2017', 'legacy_code' => '1219', 'amount' => '697400.00'],
                ['row' => 13, 'label' => 'Piutang PTS I MI 2017/2018', 'legacy_code' => '1224', 'amount' => '7582500.00'],
                ['row' => 14, 'label' => 'Piutang UAS MI 2017/2018', 'legacy_code' => '1225', 'amount' => '502000.00'],
                ['row' => 15, 'label' => 'Piutang PTS II MI 2017/2018', 'legacy_code' => '1230', 'amount' => '425000.00'],
                ['row' => 16, 'label' => 'Piutang PAT kelas 6 2017/2018', 'legacy_code' => '1231', 'amount' => '160000.00'],
                ['row' => 17, 'label' => 'Piutang UM ke NUan MI 2017/2018', 'legacy_code' => '1232', 'amount' => '25000.00'],
                ['row' => 18, 'label' => 'Piutang UKK MI 2017/2018', 'legacy_code' => '1234', 'amount' => '776400.00'],
                ['row' => 19, 'label' => 'Piutang PAS I MI 2018/2019', 'legacy_code' => '1237', 'amount' => '834300.00'],
                ['row' => 20, 'label' => 'Piutang UM ke Nuan MI 2018/2019', 'legacy_code' => '1242', 'amount' => '778000.00'],
                ['row' => 21, 'label' => 'Piutang PAT MI 2018/2019', 'legacy_code' => '1243', 'amount' => '5326800.00'],
                ['row' => 22, 'label' => 'Piutang PAS I MI 2019/2020', 'legacy_code' => '1248', 'amount' => '756000.00'],
                ['row' => 23, 'label' => 'Piutang PAT kls 6 + UM ke Nuan MI 2019/2020', 'legacy_code' => '1252', 'amount' => '480000.00'],
                ['row' => 24, 'label' => 'Piutang PAT kls 1-5 2019/2020', 'legacy_code' => '1253', 'amount' => '1232000.00'],
            ],
            'receivables_pre_briva_mts' => [
                ['row' => 28, 'label' => 'Piutang Batik Siswa MTs 2016', 'legacy_code' => '1209', 'amount' => '7088000.00'],
                ['row' => 29, 'label' => 'Batik Subama MTs', 'legacy_code' => '1220', 'amount' => '8583000.00'],
                ['row' => 30, 'label' => 'Piutang UM ke NUan MTs 2016/2017', 'legacy_code' => '1219', 'amount' => '660000.00'],
                ['row' => 31, 'label' => 'Piutang UM ke NUan MTs 2017/2018', 'legacy_code' => '1232', 'amount' => '185000.00'],
                ['row' => 32, 'label' => 'Piutang UAS kelas IX ke Nuan 2017/2018', 'legacy_code' => '1233', 'amount' => '1491000.00'],
                ['row' => 33, 'label' => 'Piutang UKK MTs 2017/2018', 'legacy_code' => '1235', 'amount' => '1750000.00'],
                ['row' => 34, 'label' => 'Piutang UM ke Nuan MTs 2018/2019', 'legacy_code' => '1242', 'amount' => '1800000.00'],
                ['row' => 35, 'label' => 'Piutang PAT MTs 2018/2019', 'legacy_code' => '1244', 'amount' => '8052150.00'],
                ['row' => 36, 'label' => 'Piutang MOPDIK 2019', 'legacy_code' => '1246', 'amount' => '2328100.00'],
                ['row' => 37, 'label' => 'Piutang PHT & PAS MTs 2019/2020', 'legacy_code' => '1251', 'amount' => '24442050.00'],
                ['row' => 38, 'label' => 'Piutang PAT MTs 2019/2020', 'legacy_code' => '1255', 'amount' => '140000.00'],
            ],
            'receivables_post_briva' => [
                ['row' => 44, 'label' => 'Piutang Modul II 2021/2022', 'legacy_code' => '1277', 'amount' => '660000.00'],
                ['row' => 45, 'label' => 'Piutang PAT & UM ke Nuan MI 2021/2022', 'legacy_code' => '1279', 'amount' => '185000.00'],
                ['row' => 46, 'label' => 'Piutang PAT kls 1-5 2021/2022', 'legacy_code' => '1282', 'amount' => '729150.00'],
                ['row' => 47, 'label' => 'Batik Siswa MI 2022', 'legacy_code' => '1283', 'amount' => '1750000.00'],
                ['row' => 48, 'label' => 'Batik Siswa MI 2023', 'legacy_code' => '1283-2023', 'amount' => '1800000.00'],
                ['row' => 49, 'label' => 'Piutang Modul I 2022/2023', 'legacy_code' => '1285', 'amount' => '987000.00'],
                ['row' => 50, 'label' => 'Piutang PAS MI 2022/2023', 'legacy_code' => '1287', 'amount' => '1246900.00'],
                ['row' => 51, 'label' => 'Piutang PAT & UM ke Nuan MI 2022/2023', 'legacy_code' => '1290', 'amount' => '140000.00'],
                ['row' => 52, 'label' => 'Piutang PAT kls 1-5 2022/2023', 'legacy_code' => '1293', 'amount' => '1097550.00'],
                ['row' => 53, 'label' => 'Piutang Modul I 2023/2024', 'legacy_code' => '1295', 'amount' => '36062355.00'],
                ['row' => 54, 'label' => 'Piutang PAT & UM ke Nuan MI 2023/2024', 'legacy_code' => '1298', 'amount' => '572000.00'],
                ['row' => 55, 'label' => 'Piutang Modul II 2023/2024', 'legacy_code' => '1300', 'amount' => '15238535.00'],
                ['row' => 56, 'label' => 'Piutang PAT kls 1-5 2023/2024', 'legacy_code' => '1302', 'amount' => '1014600.00'],
                ['row' => 57, 'label' => 'Piutang Modul I 2024/2025', 'legacy_code' => '1303', 'amount' => '84265360.00'],
                ['row' => 58, 'label' => 'Piutang Buku P5', 'legacy_code' => '1304', 'amount' => '2024000.00'],
                ['row' => 59, 'label' => 'Piutang PAS ASAS MI 2024/2025', 'legacy_code' => '1305', 'amount' => '4592400.00'],
                ['row' => 60, 'label' => 'Piutang Modul II 2024-2025', 'legacy_code' => '1306', 'amount' => '31295500.00'],
                ['row' => 61, 'label' => 'Piutang PAT & UM ke Nuan MI 2024/2025', 'legacy_code' => '1307', 'amount' => '2530000.00'],
                ['row' => 62, 'label' => 'Piutang UM ke Nuan MTs 2024/2025', 'legacy_code' => '1308', 'amount' => '371000.00'],
                ['row' => 63, 'label' => 'Piutang PAT kls 1-5 2024/2025', 'legacy_code' => '1309', 'amount' => '7013400.00'],
                ['row' => 64, 'label' => 'Piutang Modul I 2025/2026', 'legacy_code' => '1310', 'amount' => '16921308.00'],
                ['row' => 65, 'label' => 'Piutang ASAS MI 2025/2026', 'legacy_code' => '1313', 'amount' => '18323100.00'],
                ['row' => 66, 'label' => 'Piutang Modul II 2025/2026', 'legacy_code' => '1314', 'amount' => '155510520.00'],
                ['row' => 67, 'label' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'legacy_code' => '1316', 'amount' => '11986500.00'],
                ['row' => 68, 'label' => 'Piutang PAT kls 1-5 2025/2026', 'legacy_code' => '1317', 'amount' => '94621500.00'],
            ],
            'allocations_pre_briva' => [
                ['row' => 9, 'label' => 'Alokasi Ops PTS II MI 2016/2017', 'legacy_code' => '2112', 'amount' => '15626000.00'],
                ['row' => 10, 'label' => 'Alokasi Ops UKK MI 2016/2017', 'legacy_code' => '2117', 'amount' => '24789000.00'],
                ['row' => 11, 'label' => 'Alokasi Ops PTS I MI 2017/2018', 'legacy_code' => '2126', 'amount' => '8284500.00'],
                ['row' => 12, 'label' => 'Alokasi Ops UAS I MI 2017/2018', 'legacy_code' => '2127', 'amount' => '2090200.00'],
                ['row' => 13, 'label' => 'Alokasi Ops PTS II Kelas 1-5 MI 2017/2018', 'legacy_code' => '2130', 'amount' => '969500.00'],
                ['row' => 14, 'label' => 'Alokasi Ops PAT kelas 6 2017/2018', 'legacy_code' => '2131', 'amount' => '448000.00'],
                ['row' => 15, 'label' => 'Alokasi Ops UKK MI 2017/2018', 'legacy_code' => '2134', 'amount' => '870400.00'],
                ['row' => 16, 'label' => 'Alokasi Ops PAS I MI 2018/2019', 'legacy_code' => '2137', 'amount' => '4769100.00'],
                ['row' => 17, 'label' => 'Alokasi Ops UM ke Nuan MI 2018/2019', 'legacy_code' => '2141', 'amount' => '890000.00'],
                ['row' => 18, 'label' => 'Alokasi Ops UM ke Nuan MTs 2018/2019', 'legacy_code' => '2141-MTS', 'amount' => '462500.00'],
                ['row' => 19, 'label' => 'Alokasi Ops PAT MI 2018/2019', 'legacy_code' => '2142', 'amount' => '5326800.00'],
                ['row' => 20, 'label' => 'Alokasi Ops PAT MTs 2018/2019', 'legacy_code' => '2143', 'amount' => '2037100.00'],
                ['row' => 21, 'label' => 'Alokasi Ops PHT & PAS 2019/2020', 'legacy_code' => '2151', 'amount' => '3958200.00'],
                ['row' => 22, 'label' => 'Alokasi Ops PAT kls 6 + UM ke Nuan MI 2019/2020', 'legacy_code' => '2152', 'amount' => '400000.00'],
                ['row' => 23, 'label' => 'Alokasi Ops PAT kls 1-5 2019/2020', 'legacy_code' => '2153', 'amount' => '1032000.00'],
                ['row' => 24, 'label' => 'Alokasi Ops SK 2020', 'legacy_code' => '2157', 'amount' => '993750.00'],
                ['row' => 25, 'label' => 'Alokasi Ops Modul I 2020/2021', 'legacy_code' => '2156', 'amount' => '10496500.00'],
            ],
            'allocations_post_briva' => [
                ['row' => 29, 'label' => 'Alokasi Ops PAS MI 2021/2022', 'legacy_code' => '2171', 'amount' => '27631848.00'],
                ['row' => 30, 'label' => 'Alokasi Ops PAS MTs 2021/2022', 'legacy_code' => '2172', 'amount' => '71700.00'],
                ['row' => 31, 'label' => 'Alokasi Ops Modul II 2021/2022', 'legacy_code' => '2174', 'amount' => '28246000.00'],
                ['row' => 32, 'label' => 'Alokasi Ops PHT & PAT MTs 2021/2022', 'legacy_code' => '2175', 'amount' => '10889260.00'],
                ['row' => 33, 'label' => 'Alokasi Ops PAT & UM ke Nuan MI 2021/2022', 'legacy_code' => '2176', 'amount' => '10717000.00'],
                ['row' => 34, 'label' => 'Alokasi Ops PAT MTs 2021/2022', 'legacy_code' => '2179', 'amount' => '13051050.00'],
                ['row' => 35, 'label' => 'Alokasi Ops PAT MI kls 1-5 2021/2022', 'legacy_code' => '2180', 'amount' => '27317148.00'],
                ['row' => 36, 'label' => 'Alokasi Ops PHT I MTs 2022/2023', 'legacy_code' => '2181', 'amount' => '19425650.00'],
                ['row' => 37, 'label' => 'Alokasi Ops Modul I 2022/2023', 'legacy_code' => '2182', 'amount' => '30272766.00'],
                ['row' => 38, 'label' => 'Alokasi Ops PAS MTs 2022/2023', 'legacy_code' => '2183', 'amount' => '18261600.00'],
                ['row' => 39, 'label' => 'Alokasi Ops PAS MI 2022/2023', 'legacy_code' => '2184', 'amount' => '34008618.06'],
                ['row' => 40, 'label' => 'Alokasi Ops PHT & PAT MTs 2022/2023', 'legacy_code' => '2185', 'amount' => '22339100.00'],
                ['row' => 41, 'label' => 'Alokasi Ops Modul II 2022/2023', 'legacy_code' => '2186', 'amount' => '47047744.13'],
                ['row' => 42, 'label' => 'Alokasi Ops PAT & UM ke Nuan MI 2022/2023', 'legacy_code' => '2188', 'amount' => '15644050.00'],
                ['row' => 43, 'label' => 'Alokasi Ops PAT MTs 2022/2023', 'legacy_code' => '2190', 'amount' => '19309050.00'],
                ['row' => 44, 'label' => 'Alokasi Ops PAT MI kls 1-5 2022/2023', 'legacy_code' => '2191', 'amount' => '51545260.00'],
                ['row' => 45, 'label' => 'SK 2023', 'legacy_code' => '2187', 'amount' => '18400000.00'],
                ['row' => 46, 'label' => 'Alokasi Ops PHT I MTs 2023/2024', 'legacy_code' => '2192', 'amount' => '14857750.00'],
                ['row' => 47, 'label' => 'Alokasi Ops Modul I 2023/2024', 'legacy_code' => '2194', 'amount' => '62884211.00'],
                ['row' => 48, 'label' => 'Alokasi Ops PAS MTs 2023/2024', 'legacy_code' => '2196', 'amount' => '30929940.00'],
                ['row' => 49, 'label' => 'Alokasi Ops PAT & UM ke Nuan MI 2023/2024', 'legacy_code' => '2197', 'amount' => '34099950.00'],
                ['row' => 50, 'label' => 'Alokasi Ops PHT & PAT MTs 2023/2024', 'legacy_code' => '2198', 'amount' => '23040500.00'],
                ['row' => 51, 'label' => 'Alokasi Ops Modul II 2023/2024', 'legacy_code' => '2199', 'amount' => '47637403.00'],
                ['row' => 52, 'label' => 'Alokasi Ops PAT MTs 2023/2024', 'legacy_code' => '2200', 'amount' => '20793040.00'],
                ['row' => 53, 'label' => 'Alokasi Ops PAT MI kls 1-5 2023/2024', 'legacy_code' => '2201', 'amount' => '98286923.61'],
                ['row' => 54, 'label' => 'Alokasi Ops Modul I 2024/2025', 'legacy_code' => '2202', 'amount' => '132776732.00'],
                ['row' => 55, 'label' => 'Alokasi Ops Buku P5', 'legacy_code' => '2203', 'amount' => '29143100.00'],
                ['row' => 56, 'label' => 'Alokasi Ops PAS ASAS MI 2024/2025', 'legacy_code' => '2204', 'amount' => '54126786.20'],
                ['row' => 57, 'label' => 'Alokasi Ops Modul II 2024/2025', 'legacy_code' => '2206', 'amount' => '48068760.00'],
                ['row' => 58, 'label' => 'Alokasi Ops PAT & UM ke Nuan MI 2024/2025', 'legacy_code' => '2208', 'amount' => '52151750.00'],
                ['row' => 59, 'label' => 'Alokasi Ops PAT MI 2024/2025', 'legacy_code' => '2210', 'amount' => '44468470.00'],
                ['row' => 60, 'label' => 'Alokasi Ops UM ke NU an MTs 2024/2025', 'legacy_code' => '2209', 'amount' => '7606000.00'],
                ['row' => 61, 'label' => 'Alokasi Ops Modul I 2025/2026', 'legacy_code' => '2211', 'amount' => '22566242.00'],
                ['row' => 62, 'label' => 'Alokasi ASAS MI 2025/2026', 'legacy_code' => '2214', 'amount' => '200213118.00'],
                ['row' => 63, 'label' => 'Alokasi Modul II 2025/2026', 'legacy_code' => '2216', 'amount' => '443581250.00'],
                ['row' => 64, 'label' => 'Alokasi PAT & UM ke Nuan MI 2025/2026', 'legacy_code' => '2218', 'amount' => '17232412.00'],
                ['row' => 65, 'label' => 'Alokasi Ops PAT kls 1-5 2025/2026 (Excel: Piutang PAT kls 1-5)', 'legacy_code' => '2220', 'amount' => '233793700.00'],
                ['row' => 66, 'label' => 'Alokasi SK 2025', 'legacy_code' => '2215', 'amount' => '64862500.00'],
            ],
            'excel_totals' => [
                'total_receivables_pre_briva' => '115465800.00',
                'total_receivables_post_briva' => '490937678.00',
                'total_receivables' => '606403478.00',
                'total_aktiva' => '2087794882.00',
                'total_allocations_pre_briva' => '83443550.00',
                'total_allocations_post_briva' => '2077298382.00',
                'excel_e78_reported' => '2087794882.00',
                'full_allocations_sum' => '2160741932.00',
                'd_p13_01_omitted_e9_to_e24' => '72947050.00',
            ],
        ];
    }

    /**
     * Sheet 2: REKAP REK GIRO 308 (3 transactions, rows 10..12).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function giro308Rows(): array
    {
        return [
            ['row' => 10, 'date' => '2026-07-14', 'counterparty' => "MI Ma'arif NU 01 Panisihan", 'description' => 'Iuran Siswa 2025/2026', 'code' => '4135', 'debit' => '0.00', 'credit' => '55000.00', 'balance' => '102010926.20'],
            ['row' => 11, 'date' => '2026-07-25', 'counterparty' => 'Bunga Rekening ( Bank )', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '41255.00', 'balance' => '102052181.20'],
            ['row' => 12, 'date' => '2026-07-25', 'counterparty' => 'Pajak Bulanan ( Bank )', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '8251.00', 'credit' => '0.00', 'balance' => '102043930.20'],
        ];
    }

    /**
     * Sheet 3: REKAP REK GIRO 304 (87 transactions, rows 8..94).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function giro304Rows(): array
    {
        return [
            ['row' => 8, 'date' => '2026-07-01', 'counterparty' => "MI Ma'arif NU 01 Sidaurip", 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '2755400.00', 'balance' => '506795956.00'],
            ['row' => 9, 'date' => '2026-07-01', 'counterparty' => 'MI Darwata Glempang', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '1832000.00', 'credit' => '0.00', 'balance' => '504963956.00'],
            ['row' => 10, 'date' => '2026-07-01', 'counterparty' => 'MI Darwata Glempang', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '285000.00', 'credit' => '0.00', 'balance' => '504678956.00'],
            ['row' => 11, 'date' => '2026-07-01', 'counterparty' => 'MI Darwata Glempang', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '402000.00', 'credit' => '0.00', 'balance' => '504276956.00'],
            ['row' => 12, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Maos', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '366000.00', 'credit' => '0.00', 'balance' => '503910956.00'],
            ['row' => 13, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Maos', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '14500.00', 'credit' => '0.00', 'balance' => '503896456.00'],
            ['row' => 14, 'date' => '2026-07-03', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '503893956.00'],
            ['row' => 15, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Maos', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '429250.00', 'credit' => '0.00', 'balance' => '503464706.00'],
            ['row' => 16, 'date' => '2026-07-03', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '503462206.00'],
            ['row' => 17, 'date' => '2026-07-03', 'counterparty' => 'Alokasi Pengawas Cipari, Karangpucung, Cimanggu', 'description' => 'Alokasi Ops Modul I 2025/2026', 'code' => '2211', 'debit' => '2631000.00', 'credit' => '0.00', 'balance' => '500831206.00'],
            ['row' => 18, 'date' => '2026-07-03', 'counterparty' => 'Alokasi Pengawas Cipari, Karangpucung, Cimanggu', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '529800.00', 'credit' => '0.00', 'balance' => '500301406.00'],
            ['row' => 19, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Kawunganten', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '1556750.00', 'credit' => '0.00', 'balance' => '498744656.00'],
            ['row' => 20, 'date' => '2026-07-03', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '498742156.00'],
            ['row' => 21, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Adipala', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '227250.00', 'credit' => '0.00', 'balance' => '498514906.00'],
            ['row' => 22, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Adipala', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '1764750.00', 'credit' => '0.00', 'balance' => '496750156.00'],
            ['row' => 23, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Sidareja', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '240750.00', 'credit' => '0.00', 'balance' => '496509406.00'],
            ['row' => 24, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Sidareja', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '2102750.00', 'credit' => '0.00', 'balance' => '494406656.00'],
            ['row' => 25, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Karangpucung', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '717500.00', 'credit' => '0.00', 'balance' => '493689156.00'],
            ['row' => 26, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Karangpucung', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '146250.00', 'credit' => '0.00', 'balance' => '493542906.00'],
            ['row' => 27, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Karangpucung', 'description' => 'Alokasi Ops Modul I 2025/2026', 'code' => '2211', 'debit' => '2913500.00', 'credit' => '0.00', 'balance' => '490629406.00'],
            ['row' => 28, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops Modul I 2025/2026', 'code' => '2211', 'debit' => '1700000.00', 'credit' => '0.00', 'balance' => '488929406.00'],
            ['row' => 29, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '496750.00', 'credit' => '0.00', 'balance' => '488432656.00'],
            ['row' => 30, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '825500.00', 'credit' => '0.00', 'balance' => '487607156.00'],
            ['row' => 31, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '4616000.00', 'credit' => '0.00', 'balance' => '482991156.00'],
            ['row' => 32, 'date' => '2026-07-03', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '19317500.00', 'credit' => '0.00', 'balance' => '463673656.00'],
            ['row' => 33, 'date' => '2026-07-06', 'counterparty' => 'Subsidi Kegiatan Peningkatan Kapasitas Ka MTs Clp', 'description' => 'Biaya Operasional Kegiatan', 'code' => '5159', 'debit' => '5000000.00', 'credit' => '0.00', 'balance' => '458673656.00'],
            ['row' => 34, 'date' => '2026-07-07', 'counterparty' => 'FK2MI Gandrungmangu', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '416000.00', 'credit' => '0.00', 'balance' => '458257656.00'],
            ['row' => 35, 'date' => '2026-07-07', 'counterparty' => 'MI Al Kholidiyah Widarapayung Wetan', 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '775500.00', 'balance' => '459033156.00'],
            ['row' => 36, 'date' => '2026-07-07', 'counterparty' => 'MI Al Kholidiyah Widarapayung Wetan', 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '3450300.00', 'balance' => '462483456.00'],
            ['row' => 37, 'date' => '2026-07-08', 'counterparty' => "SMP Ma'arif NU 01 Wanareja", 'description' => 'Piutang LKS ke NU an II MTs 2025/2026', 'code' => '1315', 'debit' => '0.00', 'credit' => '442000.00', 'balance' => '462925456.00'],
            ['row' => 38, 'date' => '2026-07-08', 'counterparty' => 'Pembayaran BPJS Karyawan', 'description' => 'Biaya BPJS Ketenagakerjaan', 'code' => '5102', 'debit' => '679998.00', 'credit' => '0.00', 'balance' => '462245458.00'],
            ['row' => 39, 'date' => '2026-07-09', 'counterparty' => "Pulsa HP SK Ma'arif", 'description' => 'Biaya Listrik, air, Telp.', 'code' => '5107', 'debit' => '50000.00', 'credit' => '0.00', 'balance' => '462195458.00'],
            ['row' => 40, 'date' => '2026-07-09', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '1500.00', 'credit' => '0.00', 'balance' => '462193958.00'],
            ['row' => 41, 'date' => '2026-07-09', 'counterparty' => 'AULA 10 Pcs', 'description' => 'Biaya Koran & Majalah', 'code' => '5108', 'debit' => '300000.00', 'credit' => '0.00', 'balance' => '461893958.00'],
            ['row' => 42, 'date' => '2026-07-09', 'counterparty' => "Pulsa HP Call Centre Ma'arif", 'description' => 'Biaya Listrik, air, Telp.', 'code' => '5107', 'debit' => '50000.00', 'credit' => '0.00', 'balance' => '461843958.00'],
            ['row' => 43, 'date' => '2026-07-09', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '1500.00', 'credit' => '0.00', 'balance' => '461842458.00'],
            ['row' => 44, 'date' => '2026-07-09', 'counterparty' => 'CV. DUTA AKSARA', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '26000000.00', 'credit' => '0.00', 'balance' => '435842458.00'],
            ['row' => 45, 'date' => '2026-07-10', 'counterparty' => 'Biaya Tagihan Listrik , PDAM, Telkom', 'description' => 'Biaya Listrik, air, Telp.', 'code' => '5107', 'debit' => '954000.00', 'credit' => '0.00', 'balance' => '434888458.00'],
            ['row' => 46, 'date' => '2026-07-10', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '434885958.00'],
            ['row' => 47, 'date' => '2026-07-10', 'counterparty' => 'PW MAARIF JATENG', 'description' => 'Pembelian Batik Siswa', 'code' => '3110', 'debit' => '10000000.00', 'credit' => '0.00', 'balance' => '424885958.00'],
            ['row' => 48, 'date' => '2026-07-10', 'counterparty' => 'FK2MI CIPARI', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '16134500.00', 'credit' => '0.00', 'balance' => '408751458.00'],
            ['row' => 49, 'date' => '2026-07-10', 'counterparty' => 'FK2MI CIPARI', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '549250.00', 'credit' => '0.00', 'balance' => '408202208.00'],
            ['row' => 50, 'date' => '2026-07-10', 'counterparty' => 'FK2MI CIPARI', 'description' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026', 'code' => '2218', 'debit' => '630000.00', 'credit' => '0.00', 'balance' => '407572208.00'],
            ['row' => 51, 'date' => '2026-07-10', 'counterparty' => 'FK2MI CIPARI', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '4277000.00', 'credit' => '0.00', 'balance' => '403295208.00'],
            ['row' => 52, 'date' => '2026-07-10', 'counterparty' => "Kontribusi Ma'arif ke PCNU", 'description' => 'Biaya Kontribusi ke PCNU', 'code' => '5172', 'debit' => '6500000.00', 'credit' => '0.00', 'balance' => '396795208.00'],
            ['row' => 53, 'date' => '2026-07-10', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '396792708.00'],
            ['row' => 54, 'date' => '2026-07-10', 'counterparty' => 'FK2MI Sidareja', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '7440500.00', 'credit' => '0.00', 'balance' => '389352208.00'],
            ['row' => 55, 'date' => '2026-07-13', 'counterparty' => 'Biaya pembangunan masjid MANUJER', 'description' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '25000000.00', 'credit' => '0.00', 'balance' => '364352208.00'],
            ['row' => 56, 'date' => '2026-07-13', 'counterparty' => 'DUTA AKSARA', 'description' => 'Alokasi Ops LKS Ke NU an II MTs 2025/2026', 'code' => '2217', 'debit' => '8995500.00', 'credit' => '0.00', 'balance' => '355356708.00'],
            ['row' => 57, 'date' => '2026-07-13', 'counterparty' => 'Mengembalikan kelebihan transfer dari MI Welahan', 'description' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '50000.00', 'credit' => '0.00', 'balance' => '355306708.00'],
            ['row' => 58, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Binangun', 'description' => 'Alokasi Ops Modul I 2025/2026', 'code' => '2211', 'debit' => '672000.00', 'credit' => '0.00', 'balance' => '354634708.00'],
            ['row' => 59, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Binangun', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '418500.00', 'credit' => '0.00', 'balance' => '354216208.00'],
            ['row' => 60, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Binangun', 'description' => 'Alokasi Ops ASAS MI 2025/2026', 'code' => '2214', 'debit' => '400800.00', 'credit' => '0.00', 'balance' => '353815408.00'],
            ['row' => 61, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Binangun', 'description' => 'Alokasi Ops PAT MI kls 1 - 5 2025/2026', 'code' => '2220', 'debit' => '310800.00', 'credit' => '0.00', 'balance' => '353504608.00'],
            ['row' => 62, 'date' => '2026-07-13', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '353502108.00'],
            ['row' => 63, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Kesugihan', 'description' => 'Alokasi Ops Modul II 2024/2025', 'code' => '2206', 'debit' => '162000.00', 'credit' => '0.00', 'balance' => '353340108.00'],
            ['row' => 64, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Kesugihan', 'description' => 'Alokasi Ops PAS ASAS MI 2024/2025', 'code' => '2204', 'debit' => '308600.00', 'credit' => '0.00', 'balance' => '353031508.00'],
            ['row' => 65, 'date' => '2026-07-13', 'counterparty' => 'Pengawas Kesugihan', 'description' => 'Alokasi Ops PAT MI 2024/2025', 'code' => '2210', 'debit' => '259200.00', 'credit' => '0.00', 'balance' => '352772308.00'],
            ['row' => 66, 'date' => '2026-07-13', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '352769808.00'],
            ['row' => 67, 'date' => '2026-07-14', 'counterparty' => 'BIDMI', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '12648000.00', 'credit' => '0.00', 'balance' => '340121808.00'],
            ['row' => 68, 'date' => '2026-07-14', 'counterparty' => 'KKM Kabupaten', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '18000000.00', 'credit' => '0.00', 'balance' => '322121808.00'],
            ['row' => 69, 'date' => '2026-07-14', 'counterparty' => 'KKM Kabupaten', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '1000000.00', 'credit' => '0.00', 'balance' => '321121808.00'],
            ['row' => 70, 'date' => '2026-07-15', 'counterparty' => 'Pindahan dana dari rekening Tabungan', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '400000000.00', 'balance' => '721121808.00'],
            ['row' => 71, 'date' => '2026-07-17', 'counterparty' => 'FK2MI Maos', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '1882500.00', 'credit' => '0.00', 'balance' => '719239308.00'],
            ['row' => 72, 'date' => '2026-07-17', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '719236808.00'],
            ['row' => 73, 'date' => '2026-07-22', 'counterparty' => 'BUMNU', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '30000000.00', 'credit' => '0.00', 'balance' => '689236808.00'],
            ['row' => 74, 'date' => '2026-07-24', 'counterparty' => 'PW MAARIF JATENG', 'description' => 'Pembelian Batik Siswa', 'code' => '3110', 'debit' => '10000000.00', 'credit' => '0.00', 'balance' => '679236808.00'],
            ['row' => 75, 'date' => '2026-07-25', 'counterparty' => 'DUTA AKSARA', 'description' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '4384000.00', 'credit' => '0.00', 'balance' => '674852808.00'],
            ['row' => 76, 'date' => '2026-07-25', 'counterparty' => 'Bunga Rekening ( Bank )', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '299260.00', 'balance' => '675152068.00'],
            ['row' => 77, 'date' => '2026-07-25', 'counterparty' => 'Pajak Bulanan ( Bank )', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '59852.00', 'credit' => '0.00', 'balance' => '675092216.00'],
            ['row' => 78, 'date' => '2026-07-25', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '5000.00', 'credit' => '0.00', 'balance' => '675087216.00'],
            ['row' => 79, 'date' => '2026-07-27', 'counterparty' => "MTs Ma'arif NU Cimanggu", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '120000.00', 'balance' => '675207216.00'],
            ['row' => 80, 'date' => '2026-07-27', 'counterparty' => "MTs Ma'arif NU Sidareja", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '1080000.00', 'balance' => '676287216.00'],
            ['row' => 81, 'date' => '2026-07-28', 'counterparty' => "MTS Ma'arif 02 Gandrungmangu", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '240000.00', 'balance' => '676527216.00'],
            ['row' => 82, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif NU 02 Widarapayung Kulon", 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '4960500.00', 'balance' => '681487716.00'],
            ['row' => 83, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif NU 02 Widarapayung Kulon", 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '564000.00', 'balance' => '682051716.00'],
            ['row' => 84, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif NU 02 Widarapayung Kulon", 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '2241500.00', 'balance' => '684293216.00'],
            ['row' => 85, 'date' => '2026-07-29', 'counterparty' => "MTs Ma'arif Sikampuh Kroya", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '1800000.00', 'balance' => '686093216.00'],
            ['row' => 86, 'date' => '2026-07-30', 'counterparty' => 'DP Pembayaran Banner dan Bendera Pramuka', 'description' => 'SAKOMA', 'code' => '4126', 'debit' => '3000000.00', 'credit' => '0.00', 'balance' => '683093216.00'],
            ['row' => 87, 'date' => '2026-07-30', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '683090716.00'],
            ['row' => 88, 'date' => '2026-07-31', 'counterparty' => 'MI Muktisari - Pengembalian Kelebihan Transfer', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '50000.00', 'credit' => '0.00', 'balance' => '683040716.00'],
            ['row' => 89, 'date' => '2026-07-31', 'counterparty' => "Ayub Nu'man", 'description' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '1900000.00', 'credit' => '0.00', 'balance' => '681140716.00'],
            ['row' => 90, 'date' => '2026-07-31', 'counterparty' => 'Nofa Prianto', 'description' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '2950000.00', 'credit' => '0.00', 'balance' => '678190716.00'],
            ['row' => 91, 'date' => '2026-07-31', 'counterparty' => 'Pak Aris', 'description' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '500000.00', 'credit' => '0.00', 'balance' => '677690716.00'],
            ['row' => 92, 'date' => '2026-07-31', 'counterparty' => "Rifa'atul Mahmudah", 'description' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '2220000.00', 'credit' => '0.00', 'balance' => '675470716.00'],
            ['row' => 93, 'date' => '2026-07-31', 'counterparty' => 'Amin Maksum', 'description' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '3090000.00', 'credit' => '0.00', 'balance' => '672380716.00'],
            ['row' => 94, 'date' => '2026-07-31', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '2500.00', 'credit' => '0.00', 'balance' => '672378216.00'],
        ];
    }

    /**
     * Sheet 4: REKAP REK TABUNGAN 538 (91 transactions, rows 8..98).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tabungan538Rows(): array
    {
        return [
            ['row' => 8, 'date' => '2026-07-01', 'counterparty' => 'MI Kun Anta Cilongkrang', 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '2776500.00', 'balance' => '809185454.80'],
            ['row' => 9, 'date' => '2026-07-01', 'counterparty' => 'MI Kun Anta Cilongkrang', 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '1388400.00', 'balance' => '810573854.80'],
            ['row' => 10, 'date' => '2026-07-02', 'counterparty' => 'MTs Miftahul Huda Karangpucung', 'description' => 'Piutang LKS ke NU an II MTs 2025/2026', 'code' => '1315', 'debit' => '0.00', 'credit' => '994500.00', 'balance' => '811568354.80'],
            ['row' => 11, 'date' => '2026-07-02', 'counterparty' => 'MI Ya Bakii Welahan Wetan', 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '9714000.00', 'balance' => '821282354.80'],
            ['row' => 12, 'date' => '2026-07-02', 'counterparty' => 'MI Darwata Mujur Lor', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '822232354.80'],
            ['row' => 13, 'date' => '2026-07-07', 'counterparty' => "MI Ma'arif NU 01 Panisihan", 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '4533000.00', 'balance' => '826765354.80'],
            ['row' => 14, 'date' => '2026-07-07', 'counterparty' => "MI Ma'arif NU 01 Panisihan", 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '1000.00', 'balance' => '826766354.80'],
            ['row' => 15, 'date' => '2026-07-08', 'counterparty' => 'RA Tarbiyatul Husna', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '827716354.80'],
            ['row' => 16, 'date' => '2026-07-08', 'counterparty' => '', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '828666354.80'],
            ['row' => 17, 'date' => '2026-07-09', 'counterparty' => 'MI Islamiyah Kunci', 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '4000000.00', 'balance' => '832666354.80'],
            ['row' => 18, 'date' => '2026-07-10', 'counterparty' => 'MI Islamiyah Kunci', 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '2872000.00', 'balance' => '835538354.80'],
            ['row' => 19, 'date' => '2026-07-10', 'counterparty' => "MI Ma'arif 01 Cilopadang", 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '125000.00', 'balance' => '835663354.80'],
            ['row' => 20, 'date' => '2026-07-12', 'counterparty' => "MI Ma'arif Cisumur", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '1000000.00', 'balance' => '836663354.80'],
            ['row' => 21, 'date' => '2026-07-12', 'counterparty' => 'MI Al Falah Bulaksari', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '1371000.00', 'balance' => '838034354.80'],
            ['row' => 22, 'date' => '2026-07-13', 'counterparty' => "MTs Ma'arif Patimuan", 'description' => 'Piutang LKS ke NU an II MTs 2025/2026', 'code' => '1315', 'debit' => '0.00', 'credit' => '227500.00', 'balance' => '838261854.80'],
            ['row' => 23, 'date' => '2026-07-13', 'counterparty' => 'MI Ya Bakii Welahan Wetan', 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '2300000.00', 'balance' => '840561854.80'],
            ['row' => 24, 'date' => '2026-07-15', 'counterparty' => 'MI Islamiyah Kroya', 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '1081000.00', 'balance' => '841642854.80'],
            ['row' => 25, 'date' => '2026-07-15', 'counterparty' => 'MI Islamiyah Kroya', 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '3942900.00', 'balance' => '845585754.80'],
            ['row' => 26, 'date' => '2026-07-15', 'counterparty' => "MI Ma'arif NU 04 Gentasari", 'description' => 'Iuran Siswa 2025/2026', 'code' => '4135', 'debit' => '0.00', 'credit' => '374000.00', 'balance' => '845959754.80'],
            ['row' => 27, 'date' => '2026-07-15', 'counterparty' => "MI Ma'arif NU Gandrungmanis", 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '300000.00', 'balance' => '846259754.80'],
            ['row' => 28, 'date' => '2026-07-15', 'counterparty' => "MI Ma'arif 04 Gentasari", 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '7110400.00', 'balance' => '853370154.80'],
            ['row' => 29, 'date' => '2026-07-15', 'counterparty' => 'Pindah Dana ke Rekening Giro', 'description' => 'Mutasi Rekening / Pemindahan Dana', 'code' => '5001', 'debit' => '400000000.00', 'credit' => '0.00', 'balance' => '453370154.80'],
            ['row' => 30, 'date' => '2026-07-15', 'counterparty' => 'Penarikan Tunai', 'description' => 'Kas', 'code' => '1101', 'debit' => '50000000.00', 'credit' => '0.00', 'balance' => '403370154.80'],
            ['row' => 31, 'date' => '2026-07-15', 'counterparty' => 'SMK Tarbiyatul Husna', 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '124000.00', 'balance' => '403494154.80'],
            ['row' => 32, 'date' => '2026-07-15', 'counterparty' => 'MI PP El Bayan Padangsari', 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '5000000.00', 'balance' => '408494154.80'],
            ['row' => 33, 'date' => '2026-07-15', 'counterparty' => 'MI Darwata Padangsari', 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '300000.00', 'balance' => '408794154.80'],
            ['row' => 34, 'date' => '2026-07-15', 'counterparty' => 'Bunga Rekening ( Bank )', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '370984.00', 'balance' => '409165138.80'],
            ['row' => 35, 'date' => '2026-07-15', 'counterparty' => 'Pajak Bulanan ( Bank )', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '74197.00', 'credit' => '0.00', 'balance' => '409090941.80'],
            ['row' => 36, 'date' => '2026-07-16', 'counterparty' => "MTs Ma'arif NU 01 Jeruklegi", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '600000.00', 'balance' => '409690941.80'],
            ['row' => 37, 'date' => '2026-07-16', 'counterparty' => "MI Ma'arif 01 Cilopadang", 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '100000.00', 'balance' => '409790941.80'],
            ['row' => 38, 'date' => '2026-07-16', 'counterparty' => "MI Ma'arif 09 Pucung Lor", 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '7375500.00', 'balance' => '417166441.80'],
            ['row' => 39, 'date' => '2026-07-16', 'counterparty' => "MI Ma'arif 09 Pucung Lor", 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '681500.00', 'balance' => '417847941.80'],
            ['row' => 40, 'date' => '2026-07-16', 'counterparty' => "MI Ma'arif 09 Pucung Lor", 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '3378400.00', 'balance' => '421226341.80'],
            ['row' => 41, 'date' => '2026-07-16', 'counterparty' => 'Adm Bank', 'description' => 'Biaya Administrasi & Umum', 'code' => '5116', 'debit' => '6500.00', 'credit' => '0.00', 'balance' => '421219841.80'],
            ['row' => 42, 'date' => '2026-07-18', 'counterparty' => 'MTs Banumangun Kedungreja', 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '51000.00', 'balance' => '421270841.80'],
            ['row' => 43, 'date' => '2026-07-18', 'counterparty' => "MTs Ma'arif Purwasari Wanareja", 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '204000.00', 'balance' => '421474841.80'],
            ['row' => 44, 'date' => '2026-07-20', 'counterparty' => 'MTs Nurul Huda Karangpucung', 'description' => 'Piutang LKS ke NU an II MTs 2025/2026', 'code' => '1315', 'debit' => '0.00', 'credit' => '1332500.00', 'balance' => '422807341.80'],
            ['row' => 45, 'date' => '2026-07-20', 'counterparty' => 'MTs Nurul Huda Karangpucung', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '423757341.80'],
            ['row' => 46, 'date' => '2026-07-20', 'counterparty' => 'MI Mafatihul Huda Bantarsari', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '424707341.80'],
            ['row' => 47, 'date' => '2026-07-20', 'counterparty' => "MI Ma'arif 01 Cinyawang", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '2000000.00', 'balance' => '426707341.80'],
            ['row' => 48, 'date' => '2026-07-20', 'counterparty' => "MI Ma'arif Plus Karangreja", 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '170000.00', 'balance' => '426877341.80'],
            ['row' => 49, 'date' => '2026-07-20', 'counterparty' => "MI Ma'arif 02 Jeruklegi Wetan", 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '2538000.00', 'balance' => '429415341.80'],
            ['row' => 50, 'date' => '2026-07-20', 'counterparty' => "MI Ma'arif 02 Jeruklegi Wetan", 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '376000.00', 'balance' => '429791341.80'],
            ['row' => 51, 'date' => '2026-07-20', 'counterparty' => "MI Ma'arif 02 Jeruklegi Wetan", 'description' => 'Piutang PAT kls 1-5 2025/2026', 'code' => '1317', 'debit' => '0.00', 'credit' => '1143900.00', 'balance' => '430935241.80'],
            ['row' => 52, 'date' => '2026-07-21', 'counterparty' => 'MI Darwata Mujur Lor', 'description' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '300000.00', 'balance' => '431235241.80'],
            ['row' => 53, 'date' => '2026-07-23', 'counterparty' => "MI Ma'arif Rawaapu", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '431635241.80'],
            ['row' => 54, 'date' => '2026-07-23', 'counterparty' => 'RA Raden Fatah Sidamulya', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00', 'balance' => '431685241.80'],
            ['row' => 55, 'date' => '2026-07-23', 'counterparty' => "MI Ma'arif NU 01 Bojong", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00', 'balance' => '432635241.80'],
            ['row' => 56, 'date' => '2026-07-24', 'counterparty' => "MI Ma'arif NU 01 Bojong", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '50000.00', 'balance' => '432685241.80'],
            ['row' => 57, 'date' => '2026-07-24', 'counterparty' => 'SMP Diponegoro Majenang', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '8000000.00', 'balance' => '440685241.80'],
            ['row' => 58, 'date' => '2026-07-24', 'counterparty' => "MI Ma'arif 02 Salebu", 'description' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '2582500.00', 'balance' => '443267741.80'],
            ['row' => 59, 'date' => '2026-07-27', 'counterparty' => 'Faozan Pelunasan Buku', 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '30000000.00', 'balance' => '473267741.80'],
            ['row' => 60, 'date' => '2026-07-27', 'counterparty' => 'MTs Al Mukaromah Sampang', 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '840000.00', 'balance' => '474107741.80'],
            ['row' => 61, 'date' => '2026-07-27', 'counterparty' => "MTs Ma'arif NU 01 Gandrungmangu", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '1800000.00', 'balance' => '475907741.80'],
            ['row' => 62, 'date' => '2026-07-27', 'counterparty' => "SMP Ma'arif NU 01 Majenang", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '240000.00', 'balance' => '476147741.80'],
            ['row' => 63, 'date' => '2026-07-27', 'counterparty' => 'MTs Al Ikhsan Wanareja', 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '420000.00', 'balance' => '476567741.80'],
            ['row' => 64, 'date' => '2026-07-27', 'counterparty' => "MI Ma'arif 02 Ciklapa", 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '49000.00', 'balance' => '476616741.80'],
            ['row' => 65, 'date' => '2026-07-28', 'counterparty' => "MI Ma'arif NU 02 Bajingkulon", 'description' => 'Pend. Buku NU', 'code' => '4107', 'debit' => '0.00', 'credit' => '1000000.00', 'balance' => '477616741.80'],
            ['row' => 66, 'date' => '2026-07-28', 'counterparty' => "MI Ma'arif Purwasari", 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '1000000.00', 'balance' => '478616741.80'],
            ['row' => 67, 'date' => '2026-07-28', 'counterparty' => "MI Ma'arif Purwasari", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00', 'balance' => '478966741.80'],
            ['row' => 68, 'date' => '2026-07-28', 'counterparty' => "RA Ma'arif Al Falah Sidamulya", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00', 'balance' => '479016741.80'],
            ['row' => 69, 'date' => '2026-07-28', 'counterparty' => "RA Ma'arif Al Falah Sidamulya", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '150000.00', 'balance' => '479166741.80'],
            ['row' => 70, 'date' => '2026-07-28', 'counterparty' => "MI Ma'arif NU 02 Limbangan", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '450000.00', 'balance' => '479616741.80'],
            ['row' => 71, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif NU 01 Kroya", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '800000.00', 'balance' => '480416741.80'],
            ['row' => 72, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif NU 01 Kroya", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '96000.00', 'balance' => '480512741.80'],
            ['row' => 73, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif Purwasari Wanareja", 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '360000.00', 'balance' => '480872741.80'],
            ['row' => 74, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif Purwasari Wanareja", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00', 'balance' => '481522741.80'],
            ['row' => 75, 'date' => '2026-07-28', 'counterparty' => "MI Ma'arif 01 Adimulya", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00', 'balance' => '482022741.80'],
            ['row' => 76, 'date' => '2026-07-28', 'counterparty' => 'MTs Miftahul Huda Karangpucung', 'description' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '120000.00', 'balance' => '482142741.80'],
            ['row' => 77, 'date' => '2026-07-28', 'counterparty' => 'RA Nurul Hikmah Bantar Wanareja', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00', 'balance' => '482217741.80'],
            ['row' => 78, 'date' => '2026-07-28', 'counterparty' => 'FK2MI Cipari', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '3100000.00', 'balance' => '485317741.80'],
            ['row' => 79, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif NU 01 Jeruklegi", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00', 'balance' => '485967741.80'],
            ['row' => 80, 'date' => '2026-07-28', 'counterparty' => "MTs Ma'arif NU 01 Jeruklegi", 'description' => 'Pend. Legalisir SK', 'code' => '4101', 'debit' => '0.00', 'credit' => '25000.00', 'balance' => '485992741.80'],
            ['row' => 81, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif NU 03 Karangsembung", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '486392741.80'],
            ['row' => 82, 'date' => '2026-07-29', 'counterparty' => 'MI Islamiyah Margarsari 01', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '600000.00', 'balance' => '486992741.80'],
            ['row' => 83, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif NU Tarisi", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00', 'balance' => '487492741.80'],
            ['row' => 84, 'date' => '2026-07-29', 'counterparty' => "RA Ma'arif Tarisi", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '100000.00', 'balance' => '487592741.80'],
            ['row' => 85, 'date' => '2026-07-29', 'counterparty' => "MI Ma'arif 01 Salebu", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00', 'balance' => '488092741.80'],
            ['row' => 86, 'date' => '2026-07-29', 'counterparty' => 'MTs Miftahul Huda Karangpucung', 'description' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '3000000.00', 'balance' => '491092741.80'],
            ['row' => 87, 'date' => '2026-07-29', 'counterparty' => 'RA Mergawati Kroya', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '175000.00', 'balance' => '491267741.80'],
            ['row' => 88, 'date' => '2026-07-29', 'counterparty' => "MI Al Ma'arif Jatisari 01", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00', 'balance' => '491617741.80'],
            ['row' => 89, 'date' => '2026-07-29', 'counterparty' => "RA Ma'arif Limbangan", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '175000.00', 'balance' => '491792741.80'],
            ['row' => 90, 'date' => '2026-07-30', 'counterparty' => 'MI Bantar Wanareja', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '492192741.80'],
            ['row' => 91, 'date' => '2026-07-30', 'counterparty' => '', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '492592741.80'],
            ['row' => 92, 'date' => '2026-07-30', 'counterparty' => 'RA Masitoh 10 Padangjaya', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00', 'balance' => '492667741.80'],
            ['row' => 93, 'date' => '2026-07-30', 'counterparty' => "MI Ma'arif Muktisari", 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '493067741.80'],
            ['row' => 94, 'date' => '2026-07-30', 'counterparty' => "MI Ma'arif Muktisari (kelebihan transfer)", 'description' => 'Pend. Lain-lain', 'code' => '4116', 'debit' => '0.00', 'credit' => '50000.00', 'balance' => '493117741.80'],
            ['row' => 95, 'date' => '2026-07-30', 'counterparty' => '', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00', 'balance' => '493517741.80'],
            ['row' => 96, 'date' => '2026-07-30', 'counterparty' => 'MI Islamiyah Kroya', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00', 'balance' => '494067741.80'],
            ['row' => 97, 'date' => '2026-07-30', 'counterparty' => "MI Ma'arif 01 Salebu", 'description' => 'Piutang PAT & UM ke Nuan MI 2025/2026', 'code' => '1316', 'debit' => '0.00', 'credit' => '775500.00', 'balance' => '494843241.80'],
            ['row' => 98, 'date' => '2026-07-30', 'counterparty' => 'RA Masitoh Gintungreja', 'description' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '125000.00', 'balance' => '494968241.80'],
        ];
    }

    /**
     * Sheet 5: JURNAL UMUM & REKAPITULASI — Cash (1101) vouchers before Bank Recap (rows 6..416).
     * Each entry represents one double-entry cash voucher (simple 1:1 or split credit lines).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function cashJournalEntries(): array
    {
        return [
            ['date' => '2026-07-01', 'memo' => "( MI Ma'arif NU 01 Kalisabuk )", 'lines' => [
                ['row' => 6, 'label' => 'Kas', 'code' => '1101', 'debit' => '950000.00', 'credit' => '0.00'],
                ['row' => 7, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00'],
            ]],
            ['date' => '2026-07-04', 'memo' => '( LJ photo )', 'lines' => [
                ['row' => 9, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 10, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-04', 'memo' => '( Pembelian Makasn siang )', 'lines' => [
                ['row' => 12, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '167000.00', 'credit' => '0.00'],
                ['row' => 13, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '167000.00'],
            ]],
            ['date' => '2026-07-07', 'memo' => "( Takziyah Ibunda dari Damayanti - Umi Ma'wah )", 'lines' => [
                ['row' => 15, 'label' => 'Biaya Sosial', 'code' => '5114', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 16, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-07', 'memo' => '( Konsumsi Pengantaran Batik ke Majenang )', 'lines' => [
                ['row' => 18, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '113000.00', 'credit' => '0.00'],
                ['row' => 19, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '113000.00'],
            ]],
            ['date' => '2026-07-08', 'memo' => '( Peningkatan Kapasitas Ka MTs se Kab.Cilacap di Karimun)', 'lines' => [
                ['row' => 21, 'label' => 'Biaya Perjalanan Dinas', 'code' => '5167', 'debit' => '2000000.00', 'credit' => '0.00'],
                ['row' => 22, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '2000000.00'],
            ]],
            ['date' => '2026-07-08', 'memo' => "( MI Ma'arif NU 01 Adimulya )", 'lines' => [
                ['row' => 24, 'label' => 'Kas', 'code' => '1101', 'debit' => '5577000.00', 'credit' => '0.00'],
                ['row' => 25, 'label' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '5577000.00'],
            ]],
            ['date' => '2026-07-09', 'memo' => '( Takziyah Ibunda Chanifurrohman Binangun )', 'lines' => [
                ['row' => 27, 'label' => 'Biaya Sosial', 'code' => '5114', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 28, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-09', 'memo' => '( Bensin Mobil Luxio )', 'lines' => [
                ['row' => 30, 'label' => 'Biaya Operasional Kendaraan', 'code' => '5117', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 31, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-09', 'memo' => '( Transport Antar MOPDIK keliling )', 'lines' => [
                ['row' => 33, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '250000.00', 'credit' => '0.00'],
                ['row' => 34, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '250000.00'],
            ]],
            ['date' => '2026-07-09', 'memo' => '( Beli Jajan Toples buat kantor )', 'lines' => [
                ['row' => 36, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '116000.00', 'credit' => '0.00'],
                ['row' => 37, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '116000.00'],
            ]],
            ['date' => '2026-07-09', 'memo' => '( AULA dan RISALAH )', 'lines' => [
                ['row' => 39, 'label' => 'Biaya Koran & Majalah', 'code' => '5108', 'debit' => '360000.00', 'credit' => '0.00'],
                ['row' => 40, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '360000.00'],
            ]],
            ['date' => '2026-07-10', 'memo' => '( Bensin Mobil Luxio )', 'lines' => [
                ['row' => 42, 'label' => 'Biaya Operasional Kendaraan', 'code' => '5117', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 43, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-10', 'memo' => '( Transport Antar MOPDIK ke Barat )', 'lines' => [
                ['row' => 45, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '300000.00', 'credit' => '0.00'],
                ['row' => 46, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '300000.00'],
            ]],
            ['date' => '2026-07-10', 'memo' => '( SMK Makmur Cilacap )', 'lines' => [
                ['row' => 48, 'label' => 'Kas', 'code' => '1101', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 49, 'label' => 'Pend. MOPDIK 2026', 'code' => '4110', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-11', 'memo' => '( Stopmap Kertas 5 pack )', 'lines' => [
                ['row' => 51, 'label' => 'Biaya ATK', 'code' => '5109', 'debit' => '175000.00', 'credit' => '0.00'],
                ['row' => 52, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '175000.00'],
            ]],
            ['date' => '2026-07-11', 'memo' => '( Belanja bulanan kantor, gula the kopi dll )', 'lines' => [
                ['row' => 54, 'label' => 'Biaya Kerumahtanggan', 'code' => '5110', 'debit' => '535500.00', 'credit' => '0.00'],
                ['row' => 55, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '535500.00'],
            ]],
            ['date' => '2026-07-15', 'memo' => "( MI Ma'arif 04 Gentasari )", 'lines' => [
                ['row' => 57, 'label' => 'Fit & Propertest', 'code' => '5174', 'debit' => '3335000.00', 'credit' => '0.00'],
                ['row' => 58, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '3335000.00'],
            ]],
            ['date' => '2026-07-15', 'memo' => '( Kelud Jaya )', 'lines' => [
                ['row' => 60, 'label' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '29854500.00', 'credit' => '0.00'],
                ['row' => 61, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '29854500.00'],
            ]],
            ['date' => '2026-07-15', 'memo' => '( Snack dan Buah rapat )', 'lines' => [
                ['row' => 63, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '85500.00', 'credit' => '0.00'],
                ['row' => 64, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '85500.00'],
            ]],
            ['date' => '2026-07-15', 'memo' => "( Rapat Pengurus Harian Ma'arif )", 'lines' => [
                ['row' => 66, 'label' => 'Biaya Operasional Rapat-Rapat', 'code' => '5157', 'debit' => '300000.00', 'credit' => '0.00'],
                ['row' => 67, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '300000.00'],
            ]],
            ['date' => '2026-07-16', 'memo' => '( Manajemen )', 'lines' => [
                ['row' => 69, 'label' => 'Alokasi Ops Modul II 2025/2026', 'code' => '2216', 'debit' => '14000000.00', 'credit' => '0.00'],
                ['row' => 70, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '14000000.00'],
            ]],
            ['date' => '2026-07-17', 'memo' => '( Pembelian Keyboard Logitech Portable )', 'lines' => [
                ['row' => 75, 'label' => 'Biaya ATK', 'code' => '5109', 'debit' => '340000.00', 'credit' => '0.00'],
                ['row' => 76, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '340000.00'],
            ]],
            ['date' => '2026-07-17', 'memo' => '( Expo Kab. Cilacap dan Beli Kebutuhan Dapur )', 'lines' => [
                ['row' => 78, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '189500.00', 'credit' => '0.00'],
                ['row' => 79, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '189500.00'],
            ]],
            ['date' => '2026-07-17', 'memo' => '( Cetak Foto 16R )', 'lines' => [
                ['row' => 81, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '145000.00', 'credit' => '0.00'],
                ['row' => 82, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '145000.00'],
            ]],
            ['date' => '2026-07-18', 'memo' => '( Bensin Mobil Luxio )', 'lines' => [
                ['row' => 84, 'label' => 'Biaya Operasional Kendaraan', 'code' => '5117', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 85, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-18', 'memo' => '( Sabtu Berkah )', 'lines' => [
                ['row' => 87, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '18000.00', 'credit' => '0.00'],
                ['row' => 88, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '18000.00'],
            ]],
            ['date' => '2026-07-18', 'memo' => '( MI PP Cibeunying )', 'lines' => [
                ['row' => 90, 'label' => 'Kas', 'code' => '1101', 'debit' => '17000.00', 'credit' => '0.00'],
                ['row' => 91, 'label' => 'Pend. Buku ke NUan', 'code' => '4107', 'debit' => '0.00', 'credit' => '17000.00'],
            ]],
            ['date' => '2026-07-20', 'memo' => "( MI Ma'arif Bulupayung )", 'lines' => [
                ['row' => 93, 'label' => 'Kas', 'code' => '1101', 'debit' => '1000000.00', 'credit' => '0.00'],
                ['row' => 94, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '1000000.00'],
            ]],
            ['date' => '2026-07-20', 'memo' => "( MI Ma'arif NU Bantar )", 'lines' => [
                ['row' => 96, 'label' => 'Kas', 'code' => '1101', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 97, 'label' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-20', 'memo' => '( Biaya transport distribusi batik ke arah barat )', 'lines' => [
                ['row' => 99, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '300000.00', 'credit' => '0.00'],
                ['row' => 100, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '300000.00'],
            ]],
            ['date' => '2026-07-21', 'memo' => "( MI Al Ma'arif Sidanegara )", 'lines' => [
                ['row' => 102, 'label' => 'Kas', 'code' => '1101', 'debit' => '1100000.00', 'credit' => '0.00'],
                ['row' => 103, 'label' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '1100000.00'],
            ]],
            ['date' => '2026-07-21', 'memo' => '( Putri Canda Cantika )', 'lines' => [
                ['row' => 105, 'label' => 'Kas', 'code' => '1101', 'debit' => '70000.00', 'credit' => '0.00'],
                ['row' => 106, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '70000.00'],
            ]],
            ['date' => '2026-07-21', 'memo' => '( MI Darwata Tayem Timur )', 'lines' => [
                ['row' => 108, 'label' => 'Kas', 'code' => '1101', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 109, 'label' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-21', 'memo' => "( MI Ma'arif 07 Karangmangu )", 'lines' => [
                ['row' => 111, 'label' => 'Kas', 'code' => '1101', 'debit' => '8071700.00', 'credit' => '0.00'],
                ['row' => 112, 'label' => 'Piutang Modul II 2025/2026', 'code' => '1314', 'debit' => '0.00', 'credit' => '8071700.00'],
            ]],
            ['date' => '2026-07-21', 'memo' => '( Rakor FK2MI dan Bidmi )', 'lines' => [
                ['row' => 114, 'label' => 'Biaya Operasional Rapat-Rapat', 'code' => '5157', 'debit' => '2992750.00', 'credit' => '0.00'],
                ['row' => 115, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '2992750.00'],
            ]],
            ['date' => '2026-07-22', 'memo' => '( Receh untuk isi mobil dan beli tinta stempel flash )', 'lines' => [
                ['row' => 117, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '410000.00', 'credit' => '0.00'],
                ['row' => 118, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '410000.00'],
            ]],
            ['date' => '2026-07-23', 'memo' => "( Rapat pembentukan Tim Anugerah Pendidikan Ma'arif )", 'lines' => [
                ['row' => 120, 'label' => 'Biaya Operasional Rapat-Rapat', 'code' => '5157', 'debit' => '3073000.00', 'credit' => '0.00'],
                ['row' => 121, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '3073000.00'],
            ]],
            ['date' => '2026-07-23', 'memo' => '( MI Mafatihul Huda Bantarsari )', 'lines' => [
                ['row' => 123, 'label' => 'Kas', 'code' => '1101', 'debit' => '950000.00', 'credit' => '0.00'],
                ['row' => 124, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00'],
            ]],
            ['date' => '2026-07-23', 'memo' => "( MI Ma'arif 02 Limbangan )", 'lines' => [
                ['row' => 126, 'label' => 'Kas', 'code' => '1101', 'debit' => '1000000.00', 'credit' => '0.00'],
                ['row' => 127, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '1000000.00'],
            ]],
            ['date' => '2026-07-23', 'memo' => '( Kondangan Yahya Khitan, depan kantor )', 'lines' => [
                ['row' => 129, 'label' => 'Biaya Sosial', 'code' => '5114', 'debit' => '200000.00', 'credit' => '0.00'],
                ['row' => 130, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '200000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( Kick Off program Madrasah berstandar Global )', 'lines' => [
                ['row' => 132, 'label' => 'Biaya Operasional Kegiatan', 'code' => '5159', 'debit' => '5550000.00', 'credit' => '0.00'],
                ['row' => 133, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '5550000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( Makan siang )', 'lines' => [
                ['row' => 135, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '276000.00', 'credit' => '0.00'],
                ['row' => 136, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '276000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( Bensin antar batik area Timur beserta transport 2 org )', 'lines' => [
                ['row' => 138, 'label' => 'Biaya Operasional Kendaraan', 'code' => '5117', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 139, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( MTs Al Kholidiyah Binangun )', 'lines' => [
                ['row' => 141, 'label' => 'Kas', 'code' => '1101', 'debit' => '226000.00', 'credit' => '0.00'],
                ['row' => 142, 'label' => 'Pend. Buku ke NUan', 'code' => '4107', 'debit' => '0.00', 'credit' => '226000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( Pembelian alat rumah tangga kantor )', 'lines' => [
                ['row' => 144, 'label' => 'Biaya Kerumahtanggan', 'code' => '5110', 'debit' => '398000.00', 'credit' => '0.00'],
                ['row' => 145, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '398000.00'],
            ]],
            ['date' => '2026-07-24', 'memo' => '( Pembelian Pulpen dan Amplop )', 'lines' => [
                ['row' => 150, 'label' => 'Biaya ATK', 'code' => '5109', 'debit' => '290000.00', 'credit' => '0.00'],
                ['row' => 151, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '290000.00'],
            ]],
            ['date' => '2026-07-25', 'memo' => '( Makan siang dan Es )', 'lines' => [
                ['row' => 153, 'label' => 'Biaya Konsumsi', 'code' => '5111', 'debit' => '159000.00', 'credit' => '0.00'],
                ['row' => 154, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '159000.00'],
            ]],
            ['date' => '2026-07-27', 'memo' => '( Rapat Sekretaris a/n Pak Bisri )', 'lines' => [
                ['row' => 156, 'label' => 'Biaya Operasional Rapat-Rapat', 'code' => '5157', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 157, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( Distribusi SK ke arah Barat )', 'lines' => [
                ['row' => 159, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '901000.00', 'credit' => '0.00'],
                ['row' => 160, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '901000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( Distribusi SK ke arah Timur )', 'lines' => [
                ['row' => 162, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 163, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( SMK Makmur 1 Cilacap )', 'lines' => [
                ['row' => 165, 'label' => 'Kas', 'code' => '1101', 'debit' => '1450000.00', 'credit' => '0.00'],
                ['row' => 166, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '1450000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 01 Kalisabuk )", 'lines' => [
                ['row' => 168, 'label' => 'Kas', 'code' => '1101', 'debit' => '550000.00', 'credit' => '0.00'],
                ['row' => 169, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI I'anatul Muslimin Danasri Kidul )", 'lines' => [
                ['row' => 171, 'label' => 'Kas', 'code' => '1101', 'debit' => '1492000.00', 'credit' => '0.00'],
                ['row' => 172, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
                ['row' => 173, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '950000.00'],
                ['row' => 174, 'label' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '192000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 11 Pucungkidul )", 'lines' => [
                ['row' => 176, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 177, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 07 Karangmangu )", 'lines' => [
                ['row' => 179, 'label' => 'Kas', 'code' => '1101', 'debit' => '650000.00', 'credit' => '0.00'],
                ['row' => 180, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( RA Ma'arif NU 01 Khodijah )", 'lines' => [
                ['row' => 182, 'label' => 'Kas', 'code' => '1101', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 183, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MI Darwata Glempang )', 'lines' => [
                ['row' => 185, 'label' => 'Kas', 'code' => '1101', 'debit' => '1000000.00', 'credit' => '0.00'],
                ['row' => 186, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '1000000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( RA Ma'arif NU 02 Tritih Lor )", 'lines' => [
                ['row' => 188, 'label' => 'Kas', 'code' => '1101', 'debit' => '75000.00', 'credit' => '0.00'],
                ['row' => 189, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 02 Jeruklegi Wetan )", 'lines' => [
                ['row' => 191, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 192, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MI Darwata Tayem Timur )', 'lines' => [
                ['row' => 194, 'label' => 'Kas', 'code' => '1101', 'debit' => '300000.00', 'credit' => '0.00'],
                ['row' => 195, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '300000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MI Darwata Sindangbarang )', 'lines' => [
                ['row' => 197, 'label' => 'Kas', 'code' => '1101', 'debit' => '550000.00', 'credit' => '0.00'],
                ['row' => 198, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MTs Miftahul Huda Karangpucung )', 'lines' => [
                ['row' => 200, 'label' => 'Kas', 'code' => '1101', 'debit' => '800000.00', 'credit' => '0.00'],
                ['row' => 201, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '800000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MTs Nurul Huda Karangpucung )', 'lines' => [
                ['row' => 203, 'label' => 'Kas', 'code' => '1101', 'debit' => '850000.00', 'credit' => '0.00'],
                ['row' => 204, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '850000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Baabussalam Karangpucung )', 'lines' => [
                ['row' => 206, 'label' => 'Kas', 'code' => '1101', 'debit' => '125000.00', 'credit' => '0.00'],
                ['row' => 207, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '125000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MA Ma'arif NU Cimanggu )", 'lines' => [
                ['row' => 209, 'label' => 'Kas', 'code' => '1101', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 210, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif Rejodadi )", 'lines' => [
                ['row' => 212, 'label' => 'Kas', 'code' => '1101', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 213, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif Cilempuyang )", 'lines' => [
                ['row' => 215, 'label' => 'Kas', 'code' => '1101', 'debit' => '650000.00', 'credit' => '0.00'],
                ['row' => 216, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( SMP Ma'arif NU Cimanggu )", 'lines' => [
                ['row' => 218, 'label' => 'Kas', 'code' => '1101', 'debit' => '750000.00', 'credit' => '0.00'],
                ['row' => 219, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '750000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 01 Cilopadang )", 'lines' => [
                ['row' => 221, 'label' => 'Kas', 'code' => '1101', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 222, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 01 Mulyasari )", 'lines' => [
                ['row' => 224, 'label' => 'Kas', 'code' => '1101', 'debit' => '450000.00', 'credit' => '0.00'],
                ['row' => 225, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '450000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 01 Pahonjean )", 'lines' => [
                ['row' => 231, 'label' => 'Kas', 'code' => '1101', 'debit' => '550000.00', 'credit' => '0.00'],
                ['row' => 232, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 02 Cilopadang )", 'lines' => [
                ['row' => 234, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 235, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 02 Mulyasari )", 'lines' => [
                ['row' => 237, 'label' => 'Kas', 'code' => '1101', 'debit' => '700000.00', 'credit' => '0.00'],
                ['row' => 238, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '700000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 02 Pahonjean )", 'lines' => [
                ['row' => 240, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 241, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif Boja )", 'lines' => [
                ['row' => 243, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 244, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU Padangjaya )", 'lines' => [
                ['row' => 246, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 247, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Masitoh 12 Boja )', 'lines' => [
                ['row' => 249, 'label' => 'Kas', 'code' => '1101', 'debit' => '125000.00', 'credit' => '0.00'],
                ['row' => 250, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '125000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Masithoh 13 Sepatnunggal )', 'lines' => [
                ['row' => 252, 'label' => 'Kas', 'code' => '1101', 'debit' => '50000.00', 'credit' => '0.00'],
                ['row' => 253, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Masitoh Salebu )', 'lines' => [
                ['row' => 255, 'label' => 'Kas', 'code' => '1101', 'debit' => '175000.00', 'credit' => '0.00'],
                ['row' => 256, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '175000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( SMK Diponegoro Majenang )', 'lines' => [
                ['row' => 258, 'label' => 'Kas', 'code' => '1101', 'debit' => '2750000.00', 'credit' => '0.00'],
                ['row' => 259, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '2750000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( SMP Diponegoro Majenang )', 'lines' => [
                ['row' => 261, 'label' => 'Kas', 'code' => '1101', 'debit' => '1200000.00', 'credit' => '0.00'],
                ['row' => 262, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '1200000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( SMP Ma'arif NU 01 Majenang )", 'lines' => [
                ['row' => 264, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 265, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( SMP Ma'arif NU 02 Majenang )", 'lines' => [
                ['row' => 267, 'label' => 'Kas', 'code' => '1101', 'debit' => '650000.00', 'credit' => '0.00'],
                ['row' => 268, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Raden Fatah Wanareja )', 'lines' => [
                ['row' => 270, 'label' => 'Kas', 'code' => '1101', 'debit' => '75000.00', 'credit' => '0.00'],
                ['row' => 271, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Al Ikhsan Sidamulya )', 'lines' => [
                ['row' => 273, 'label' => 'Kas', 'code' => '1101', 'debit' => '75000.00', 'credit' => '0.00'],
                ['row' => 274, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MTs Al Ikhsan Wanareja )', 'lines' => [
                ['row' => 276, 'label' => 'Kas', 'code' => '1101', 'debit' => '550000.00', 'credit' => '0.00'],
                ['row' => 277, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif Wanareja )", 'lines' => [
                ['row' => 279, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 280, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( SMK Diponegoro Cipari )', 'lines' => [
                ['row' => 282, 'label' => 'Kas', 'code' => '1101', 'debit' => '950000.00', 'credit' => '0.00'],
                ['row' => 283, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '950000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 01 Layansari )", 'lines' => [
                ['row' => 285, 'label' => 'Kas', 'code' => '1101', 'debit' => '650000.00', 'credit' => '0.00'],
                ['row' => 286, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '650000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 01 Sidaurip )", 'lines' => [
                ['row' => 288, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 289, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif 02 Layansari )", 'lines' => [
                ['row' => 291, 'label' => 'Kas', 'code' => '1101', 'debit' => '500000.00', 'credit' => '0.00'],
                ['row' => 292, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 10 Cisumur )", 'lines' => [
                ['row' => 294, 'label' => 'Kas', 'code' => '1101', 'debit' => '500000.00', 'credit' => '0.00'],
                ['row' => 295, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 11 Bulusari )", 'lines' => [
                ['row' => 297, 'label' => 'Kas', 'code' => '1101', 'debit' => '600000.00', 'credit' => '0.00'],
                ['row' => 298, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '600000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 14 Cisumur )", 'lines' => [
                ['row' => 300, 'label' => 'Kas', 'code' => '1101', 'debit' => '550000.00', 'credit' => '0.00'],
                ['row' => 301, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '550000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Tarbiyatul Husna )', 'lines' => [
                ['row' => 303, 'label' => 'Kas', 'code' => '1101', 'debit' => '25000.00', 'credit' => '0.00'],
                ['row' => 304, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '25000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( TK Diponegoro Sidaurip )', 'lines' => [
                ['row' => 306, 'label' => 'Kas', 'code' => '1101', 'debit' => '125000.00', 'credit' => '0.00'],
                ['row' => 307, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '125000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 01 Bojong )", 'lines' => [
                ['row' => 309, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 310, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Ma'arif NU 02 Bojong )", 'lines' => [
                ['row' => 315, 'label' => 'Kas', 'code' => '1101', 'debit' => '500000.00', 'credit' => '0.00'],
                ['row' => 316, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( RA Ma'arif NU 01 Mentasan )", 'lines' => [
                ['row' => 318, 'label' => 'Kas', 'code' => '1101', 'debit' => '50000.00', 'credit' => '0.00'],
                ['row' => 319, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( RA Ma'arif NU Nurul Fuad )", 'lines' => [
                ['row' => 321, 'label' => 'Kas', 'code' => '1101', 'debit' => '25000.00', 'credit' => '0.00'],
                ['row' => 322, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '25000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MA Banumangun Kedungreja )', 'lines' => [
                ['row' => 324, 'label' => 'Kas', 'code' => '1101', 'debit' => '850000.00', 'credit' => '0.00'],
                ['row' => 325, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '850000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MI Al Hassan Pasirgaru )', 'lines' => [
                ['row' => 327, 'label' => 'Kas', 'code' => '1101', 'debit' => '250000.00', 'credit' => '0.00'],
                ['row' => 328, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '250000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 01 Bumireja )", 'lines' => [
                ['row' => 330, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 331, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 01 Ciklapa )", 'lines' => [
                ['row' => 333, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 334, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 01 Rejamulya )", 'lines' => [
                ['row' => 336, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 337, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI AL Ma'arif 01 Tambaksari )", 'lines' => [
                ['row' => 339, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 340, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 02 Bumireja )", 'lines' => [
                ['row' => 342, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 343, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 02 Ciklapa )", 'lines' => [
                ['row' => 345, 'label' => 'Kas', 'code' => '1101', 'debit' => '250000.00', 'credit' => '0.00'],
                ['row' => 346, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '250000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif 02 Rejamulya )", 'lines' => [
                ['row' => 348, 'label' => 'Kas', 'code' => '1101', 'debit' => '450000.00', 'credit' => '0.00'],
                ['row' => 349, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '450000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif Bojongsari )", 'lines' => [
                ['row' => 351, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 352, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif Kedungreja )", 'lines' => [
                ['row' => 354, 'label' => 'Kas', 'code' => '1101', 'debit' => '350000.00', 'credit' => '0.00'],
                ['row' => 355, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '350000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif Sidanegara )", 'lines' => [
                ['row' => 357, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 358, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( MI Al Ma'arif Tambakreja )", 'lines' => [
                ['row' => 360, 'label' => 'Kas', 'code' => '1101', 'debit' => '450000.00', 'credit' => '0.00'],
                ['row' => 361, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '450000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MTs Al Islam Kedungreja )', 'lines' => [
                ['row' => 363, 'label' => 'Kas', 'code' => '1101', 'debit' => '400000.00', 'credit' => '0.00'],
                ['row' => 364, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '400000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( MTs Banumangun Kedungreja )', 'lines' => [
                ['row' => 366, 'label' => 'Kas', 'code' => '1101', 'debit' => '950000.00', 'credit' => '0.00'],
                ['row' => 367, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '950000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( RA Ma'arif Sidanegara )", 'lines' => [
                ['row' => 369, 'label' => 'Kas', 'code' => '1101', 'debit' => '75000.00', 'credit' => '0.00'],
                ['row' => 370, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Masitoh Sidanegara )', 'lines' => [
                ['row' => 372, 'label' => 'Kas', 'code' => '1101', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 373, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Siti Aminah )', 'lines' => [
                ['row' => 375, 'label' => 'Kas', 'code' => '1101', 'debit' => '50000.00', 'credit' => '0.00'],
                ['row' => 376, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Siti Fatimah )', 'lines' => [
                ['row' => 378, 'label' => 'Kas', 'code' => '1101', 'debit' => '100000.00', 'credit' => '0.00'],
                ['row' => 379, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '100000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => '( RA Muslimah Rejamulya )', 'lines' => [
                ['row' => 381, 'label' => 'Kas', 'code' => '1101', 'debit' => '75000.00', 'credit' => '0.00'],
                ['row' => 382, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '75000.00'],
            ]],
            ['date' => '2026-07-28', 'memo' => "( SMK Ma'arif NU Kedungreja )", 'lines' => [
                ['row' => 384, 'label' => 'Kas', 'code' => '1101', 'debit' => '500000.00', 'credit' => '0.00'],
                ['row' => 385, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '500000.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => "( RA Ma'arif Raden Fatah Sidamulya )", 'lines' => [
                ['row' => 387, 'label' => 'Kas', 'code' => '1101', 'debit' => '50000.00', 'credit' => '0.00'],
                ['row' => 388, 'label' => 'Pend. Pembuatan SK Guru', 'code' => '4103', 'debit' => '0.00', 'credit' => '50000.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => "( RA Ma'arif 01 Mentasan )", 'lines' => [
                ['row' => 390, 'label' => 'Kas', 'code' => '1101', 'debit' => '840000.00', 'credit' => '0.00'],
                ['row' => 391, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '840000.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => "( RA Ma'arif NU Nurul Fuad )", 'lines' => [
                ['row' => 396, 'label' => 'Kas', 'code' => '1101', 'debit' => '240000.00', 'credit' => '0.00'],
                ['row' => 397, 'label' => 'Pend. Batik Siswa', 'code' => '4104', 'debit' => '0.00', 'credit' => '240000.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => '( MTs Nurul Huda Karangpucung )', 'lines' => [
                ['row' => 399, 'label' => 'Kas', 'code' => '1101', 'debit' => '87500.00', 'credit' => '0.00'],
                ['row' => 400, 'label' => 'Pend. Batik Guru', 'code' => '4105', 'debit' => '0.00', 'credit' => '87500.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => '( Rapat Pembatasan Materi ASAS bersama KKM )', 'lines' => [
                ['row' => 402, 'label' => 'Biaya Operasional Rapat-Rapat', 'code' => '5157', 'debit' => '3592500.00', 'credit' => '0.00'],
                ['row' => 403, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '3592500.00'],
            ]],
            ['date' => '2026-07-29', 'memo' => '( MI Darwata Glempang )', 'lines' => [
                ['row' => 405, 'label' => 'Kas', 'code' => '1101', 'debit' => '90000.00', 'credit' => '0.00'],
                ['row' => 406, 'label' => 'Pend. Legalisir SK', 'code' => '4101', 'debit' => '0.00', 'credit' => '90000.00'],
            ]],
            ['date' => '2026-07-31', 'memo' => '( Bisaroh Pak Ghofir 2 bulan )', 'lines' => [
                ['row' => 408, 'label' => 'Biaya Sosial', 'code' => '5114', 'debit' => '900000.00', 'credit' => '0.00'],
                ['row' => 409, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '900000.00'],
            ]],
            ['date' => '2026-07-31', 'memo' => '( Gaji Karyawan Bulan Juli )', 'lines' => [
                ['row' => 411, 'label' => 'Biaya Gaji Karyawan', 'code' => '5105', 'debit' => '1600000.00', 'credit' => '0.00'],
                ['row' => 412, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '1600000.00'],
            ]],
            ['date' => '2026-07-31', 'memo' => '( Operasional Kegiatan Pengurus )', 'lines' => [
                ['row' => 414, 'label' => 'Biaya Operasional Kantor', 'code' => '5112', 'debit' => '2000000.00', 'credit' => '0.00'],
                ['row' => 415, 'label' => 'Kas', 'code' => '1101', 'debit' => '0.00', 'credit' => '2000000.00'],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function cashFlowAndEndingSummary(): array
    {
        return [
            'cash_flow' => [
                'inflow_total' => '612750899.00',
                'outflow_total' => '727905998.00',
                'net_cash_flow' => '-115155099.00',
                'bank_in_transfer_line' => '-557464699.00',
                'bank_out_transfer_line' => '700479748.00',
                'cash_opening' => '68985967.00',
                'cash_ending' => '96845917.00',
            ],
            'ending_balance' => [
                'as_of' => '2026-07-31',
                'cash' => '96845917.00',
                'receivables_pre_briva' => '115465800.00',
                'receivables_post_briva' => '401272278.00',
                'total_receivables' => '516738078.00',
                'bri_tabungan_538' => '494968241.80',
                'bri_giro_304' => '672378216.00',
                'bri_giro_308' => '102043930.20',
                'total_aktiva' => '1882974383.00',
                'total_pasiva_reported' => '1882974383.00',
            ],
            'journal_recap' => [
                'total_debit' => '1390656897.00',
                'total_credit' => '1390656897.00',
                'kas_debit' => '105286200.00',
                'kas_credit' => '77426250.00',
                'tabungan_debit' => '138639984.00',
                'tabungan_credit' => '450080697.00',
                'giro_304_debit' => '418728460.00',
                'giro_304_credit' => '250390800.00',
                'giro_308_debit' => '96255.00',
                'giro_308_credit' => '8251.00',
            ],
            'rincian_kas_riil' => [
                'cash' => '103694000.00',
                'giro_308' => '102043930.20',
                'tabungan_538' => '494968241.80',
                'giro_304' => '672378216.00',
                'total_funds' => '1373084388.00',
                'cash_discrepancy_c76' => '6848083.00',
            ],
        ];
    }

    /**
     * Legacy COA mapping table for July 2026 workbook -> canonical COA codes.
     *
     * @return array<int, array{legacy_code: string, coa_code: string, mapping_value: string}>
     */
    public static function legacyCodeMappings(): array
    {
        return [
            // Cash & Bank
            ['legacy_code' => '1101', 'coa_code' => '1110', 'mapping_value' => 'Kas Tunai (1101 -> 1110)'],
            ['legacy_code' => '1103', 'coa_code' => '1140', 'mapping_value' => 'BRI Tabungan 538 (1103 -> 1140)'],
            ['legacy_code' => '1104', 'coa_code' => '1130', 'mapping_value' => 'BRI Giro 304 (1104 -> 1130)'],
            ['legacy_code' => '1105', 'coa_code' => '1120', 'mapping_value' => 'BRI Giro 308 (1105 -> 1120)'],

            // Active & Historical Receivables (isolated to 1210 control)
            ['legacy_code' => '1203', 'coa_code' => '1210', 'mapping_value' => 'Piutang Batik Siswa 2015 -> 1210'],
            ['legacy_code' => '1209', 'coa_code' => '1210', 'mapping_value' => 'Piutang Batik Siswa MTs 2016 -> 1210'],
            ['legacy_code' => '1215', 'coa_code' => '1210', 'mapping_value' => 'Piutang PTS II MI 2016/2017 -> 1210'],
            ['legacy_code' => '1217', 'coa_code' => '1210', 'mapping_value' => 'Piutang UKK MI 2016/2017 -> 1210'],
            ['legacy_code' => '1219', 'coa_code' => '1210', 'mapping_value' => 'Piutang UM ke NUan 2016/2017 -> 1210'],
            ['legacy_code' => '1220', 'coa_code' => '1210', 'mapping_value' => 'Batik Subama MTs / Batik 2017 -> 1210'],
            ['legacy_code' => '1224', 'coa_code' => '1210', 'mapping_value' => 'Piutang PTS I 2017/2018 -> 1210'],
            ['legacy_code' => '1225', 'coa_code' => '1210', 'mapping_value' => 'Piutang UAS I 2017/2018 -> 1210'],
            ['legacy_code' => '1230', 'coa_code' => '1210', 'mapping_value' => 'Piutang PTS II MI 2017/2018 -> 1210'],
            ['legacy_code' => '1231', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 6 2017/2018 -> 1210'],
            ['legacy_code' => '1232', 'coa_code' => '1210', 'mapping_value' => 'Piutang UM ke NUan 2017/2018 -> 1210'],
            ['legacy_code' => '1233', 'coa_code' => '1210', 'mapping_value' => 'Piutang UAS kls IX 2017/2018 -> 1210'],
            ['legacy_code' => '1234', 'coa_code' => '1210', 'mapping_value' => 'Piutang UKK MI 2017/2018 -> 1210'],
            ['legacy_code' => '1235', 'coa_code' => '1210', 'mapping_value' => 'Piutang UKK MTs 2017/2018 -> 1210'],
            ['legacy_code' => '1237', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAS I MI 2018/2019 -> 1210'],
            ['legacy_code' => '1242', 'coa_code' => '1210', 'mapping_value' => 'Piutang UM ke Nuan 2018/2019 -> 1210'],
            ['legacy_code' => '1243', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT MI 2018/2019 -> 1210'],
            ['legacy_code' => '1244', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT MTs 2018/2019 -> 1210'],
            ['legacy_code' => '1246', 'coa_code' => '1210', 'mapping_value' => 'Piutang MOPDIK 2019 -> 1210'],
            ['legacy_code' => '1248', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAS I MI 2019/2020 -> 1210'],
            ['legacy_code' => '1251', 'coa_code' => '1210', 'mapping_value' => 'Piutang PHT & PAS MTs 2019/2020 -> 1210'],
            ['legacy_code' => '1252', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 6 + UM MI 2019/2020 -> 1210'],
            ['legacy_code' => '1253', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2019/2020 -> 1210'],
            ['legacy_code' => '1255', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT MTs 2019/2020 -> 1210'],
            ['legacy_code' => '1277', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul II 2021/2022 -> 1210'],
            ['legacy_code' => '1279', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT & UM MI 2021/2022 -> 1210'],
            ['legacy_code' => '1282', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2021/2022 -> 1210'],
            ['legacy_code' => '1283', 'coa_code' => '1210', 'mapping_value' => 'Piutang Batik Siswa 2022/2023 -> 1210'],
            ['legacy_code' => '1285', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul I 2022/2023 -> 1210'],
            ['legacy_code' => '1287', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAS MI 2022/2023 -> 1210'],
            ['legacy_code' => '1290', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT & UM MI 2022/2023 -> 1210'],
            ['legacy_code' => '1293', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2022/2023 -> 1210'],
            ['legacy_code' => '1295', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul I 2023/2024 -> 1210'],
            ['legacy_code' => '1298', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT & UM MI 2023/2024 -> 1210'],
            ['legacy_code' => '1300', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul II 2023/2024 -> 1210'],
            ['legacy_code' => '1302', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2023/2024 -> 1210'],
            ['legacy_code' => '1303', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul I 2024/2025 -> 1210'],
            ['legacy_code' => '1304', 'coa_code' => '1210', 'mapping_value' => 'Piutang Buku P5 -> 1210'],
            ['legacy_code' => '1305', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAS ASAS MI 2024/2025 -> 1210'],
            ['legacy_code' => '1306', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul II 2024/2025 -> 1210'],
            ['legacy_code' => '1307', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT & UM MI 2024/2025 -> 1210'],
            ['legacy_code' => '1308', 'coa_code' => '1210', 'mapping_value' => 'Piutang UM ke Nuan MTs 2024/2025 -> 1210'],
            ['legacy_code' => '1309', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2024/2025 -> 1210'],
            ['legacy_code' => '1310', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul I 2025/2026 -> 1210'],
            ['legacy_code' => '1313', 'coa_code' => '1210', 'mapping_value' => 'Piutang ASAS MI 2025/2026 -> 1210'],
            ['legacy_code' => '1314', 'coa_code' => '1210', 'mapping_value' => 'Piutang Modul II 2025/2026 -> 1210'],
            ['legacy_code' => '1315', 'coa_code' => '1210', 'mapping_value' => 'Piutang LKS ke NU an II MTs 2025/2026 (D-P13-03) -> 1210'],
            ['legacy_code' => '1316', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT & UM ke Nuan MI 2025/2026 -> 1210'],
            ['legacy_code' => '1317', 'coa_code' => '1210', 'mapping_value' => 'Piutang PAT kls 1-5 2025/2026 -> 1210'],

            // Active Fund / Allocation buckets (strictly 21xx control accounts, NEVER 2200 or 1210)
            ['legacy_code' => '2112', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PTS II MI 2016/2017 -> 2130'],
            ['legacy_code' => '2117', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops UKK MI 2016/2017 -> 2130'],
            ['legacy_code' => '2126', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PTS I MI 2017/2018 -> 2130'],
            ['legacy_code' => '2127', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops UAS I MI 2017/2018 -> 2130'],
            ['legacy_code' => '2130', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PTS II MI 2017/2018 -> 2130'],
            ['legacy_code' => '2131', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT kls 6 2017/2018 -> 2130'],
            ['legacy_code' => '2134', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops UKK MI 2017/2018 -> 2130'],
            ['legacy_code' => '2137', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS I MI 2018/2019 -> 2120'],
            ['legacy_code' => '2141', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops UM ke Nuan 2018/2019 -> 2130'],
            ['legacy_code' => '2142', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI 2018/2019 -> 2130'],
            ['legacy_code' => '2143', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MTs 2018/2019 -> 2130'],
            ['legacy_code' => '2151', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PHT & PAS 2019/2020 -> 2120'],
            ['legacy_code' => '2152', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT kls 6 + UM MI 2019/2020 -> 2130'],
            ['legacy_code' => '2153', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT kls 1-5 2019/2020 -> 2130'],
            ['legacy_code' => '2156', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul I 2020/2021 -> 2110'],
            ['legacy_code' => '2157', 'coa_code' => '2150', 'mapping_value' => 'Alokasi Ops SK 2020 -> 2150'],
            ['legacy_code' => '2171', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS MI 2021/2022 -> 2120'],
            ['legacy_code' => '2172', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS MTs 2021/2022 -> 2120'],
            ['legacy_code' => '2174', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul II 2021/2022 -> 2110'],
            ['legacy_code' => '2175', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PHT & PAT MTs 2021/2022 -> 2130'],
            ['legacy_code' => '2176', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT & UM MI 2021/2022 -> 2130'],
            ['legacy_code' => '2179', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MTs 2021/2022 -> 2130'],
            ['legacy_code' => '2180', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI kls 1-5 2021/2022 -> 2130'],
            ['legacy_code' => '2181', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PHT I MTs 2022/2023 -> 2130'],
            ['legacy_code' => '2182', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul I 2022/2023 -> 2110'],
            ['legacy_code' => '2183', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS MTs 2022/2023 -> 2120'],
            ['legacy_code' => '2184', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS MI 2022/2023 -> 2120'],
            ['legacy_code' => '2185', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PHT & PAT MTs 2022/2023 -> 2130'],
            ['legacy_code' => '2186', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul II 2022/2023 -> 2110'],
            ['legacy_code' => '2187', 'coa_code' => '2150', 'mapping_value' => 'Alokasi SK 2023 -> 2150'],
            ['legacy_code' => '2188', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT & UM MI 2022/2023 -> 2130'],
            ['legacy_code' => '2190', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MTs 2022/2023 -> 2130'],
            ['legacy_code' => '2191', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI kls 1-5 2022/2023 -> 2130'],
            ['legacy_code' => '2192', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PHT I MTs 2023/2024 -> 2130'],
            ['legacy_code' => '2194', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul I 2023/2024 -> 2110'],
            ['legacy_code' => '2196', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS MTs 2023/2024 -> 2120'],
            ['legacy_code' => '2197', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT & UM MI 2023/2024 -> 2130'],
            ['legacy_code' => '2198', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PHT & PAT MTs 2023/2024 -> 2130'],
            ['legacy_code' => '2199', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul II 2023/2024 -> 2110'],
            ['legacy_code' => '2200', 'coa_code' => '2130', 'mapping_value' => 'Legacy Excel 2200 PAT MTs 23/24 -> 2130 (never bind COA 2200)'],
            ['legacy_code' => '2201', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI kls 1-5 2023/2024 -> 2130'],
            ['legacy_code' => '2202', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul I 2024/2025 -> 2110'],
            ['legacy_code' => '2203', 'coa_code' => '2140', 'mapping_value' => 'Alokasi Ops Buku P5 -> 2140'],
            ['legacy_code' => '2204', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops PAS ASAS MI 2024/2025 -> 2120'],
            ['legacy_code' => '2206', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul II 2024/2025 -> 2110'],
            ['legacy_code' => '2208', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT & UM MI 2024/2025 -> 2130'],
            ['legacy_code' => '2209', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops UM MTs 2024/2025 -> 2130'],
            ['legacy_code' => '2210', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI 2024/2025 -> 2130'],
            ['legacy_code' => '2211', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul I 2025/2026 -> 2110'],
            ['legacy_code' => '2214', 'coa_code' => '2120', 'mapping_value' => 'Alokasi Ops ASAS MI 2025/2026 -> 2120'],
            ['legacy_code' => '2215', 'coa_code' => '2150', 'mapping_value' => 'Alokasi Ops SK 2025 -> 2150'],
            ['legacy_code' => '2216', 'coa_code' => '2110', 'mapping_value' => 'Alokasi Ops Modul II 2025/2026 -> 2110'],
            ['legacy_code' => '2217', 'coa_code' => '2140', 'mapping_value' => 'Alokasi Ops LKS Ke NU an II MTs 2025/2026 -> 2140'],
            ['legacy_code' => '2218', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT & UM ke Nuan MI 2025/2026 -> 2130'],
            ['legacy_code' => '2220', 'coa_code' => '2130', 'mapping_value' => 'Alokasi Ops PAT MI kls 1-5 2025/2026 -> 2130'],

            // Procurement / Goods Purchases (legacy 3xxx)
            ['legacy_code' => '3110', 'coa_code' => '5400', 'mapping_value' => 'Pembelian Batik Siswa (D-P13-06) -> 5400'],
            ['legacy_code' => '3120', 'coa_code' => '5400', 'mapping_value' => 'Pembelian Batik Guru -> 5400'],
            ['legacy_code' => '3200', 'coa_code' => '5400', 'mapping_value' => 'Pembelian Buku ke Nuan -> 5400'],
            ['legacy_code' => '3300', 'coa_code' => '5400', 'mapping_value' => 'Pembelian MOPDIK -> 5400'],

            // Revenue Codes (41xx)
            ['legacy_code' => '4101', 'coa_code' => '4110', 'mapping_value' => 'Pend. Legalisir SK -> 4110'],
            ['legacy_code' => '4103', 'coa_code' => '4110', 'mapping_value' => 'Pend. Pembuatan SK Guru -> 4110'],
            ['legacy_code' => '4104', 'coa_code' => '4120', 'mapping_value' => 'Pend. Batik Siswa -> 4120'],
            ['legacy_code' => '4105', 'coa_code' => '4120', 'mapping_value' => 'Pend. Batik Guru -> 4120'],
            ['legacy_code' => '4107', 'coa_code' => '4120', 'mapping_value' => 'Pend. Buku ke NUan -> 4120'],
            ['legacy_code' => '4110', 'coa_code' => '4130', 'mapping_value' => 'Pend. MOPDIK 2026 -> 4130'],
            ['legacy_code' => '4116', 'coa_code' => '4300', 'mapping_value' => 'Pend. Lain-lain / Bunga Bank override 4200 (D-P13-04 excl 400jt)'],
            ['legacy_code' => '4126', 'coa_code' => '5120', 'mapping_value' => 'SAKOMA debit outflow banner Pramuka (D-P13-06) -> 5120'],
            ['legacy_code' => '4135', 'coa_code' => '4100', 'mapping_value' => 'Iuran Siswa 2025/2026 -> 4100'],

            // Mixed & Internal Transfer Codes (D3 & R07)
            ['legacy_code' => '5000', 'coa_code' => '5400', 'mapping_value' => 'LEGACY_MIXED:5400|MANUAL_REVIEW (D3 Buku Ramadhan)'],
            ['legacy_code' => '5001', 'coa_code' => '1130', 'mapping_value' => 'INTERNAL_TRANSFER:BANK_TRANSFER (R07 P&L-neutral)'],

            // Operating Expenses (51xx)
            ['legacy_code' => '5102', 'coa_code' => '5110', 'mapping_value' => 'Biaya BPJS Ketenagakerjaan -> 5110'],
            ['legacy_code' => '5105', 'coa_code' => '5110', 'mapping_value' => 'Biaya Gaji Karyawan -> 5110'],
            ['legacy_code' => '5107', 'coa_code' => '5100', 'mapping_value' => 'Biaya Listrik, air, Telp. -> 5100'],
            ['legacy_code' => '5108', 'coa_code' => '5100', 'mapping_value' => 'Biaya Koran & Majalah -> 5100'],
            ['legacy_code' => '5109', 'coa_code' => '5100', 'mapping_value' => 'Biaya ATK -> 5100'],
            ['legacy_code' => '5110', 'coa_code' => '5100', 'mapping_value' => 'Biaya Kerumahtanggan -> 5100'],
            ['legacy_code' => '5111', 'coa_code' => '5100', 'mapping_value' => 'Biaya Konsumsi -> 5100'],
            ['legacy_code' => '5112', 'coa_code' => '5100', 'mapping_value' => 'Biaya Operasional Kantor -> 5100'],
            ['legacy_code' => '5114', 'coa_code' => '5120', 'mapping_value' => 'Biaya Sosial -> 5120'],
            ['legacy_code' => '5115', 'coa_code' => '5100', 'mapping_value' => 'Biaya Reparasi -> 5100'],
            ['legacy_code' => '5116', 'coa_code' => '5200', 'mapping_value' => 'Biaya Administrasi & Umum (Pajak Bank -> 5300) -> 5200'],
            ['legacy_code' => '5117', 'coa_code' => '5100', 'mapping_value' => 'Biaya Operasional Kendaraan -> 5100'],
            ['legacy_code' => '5157', 'coa_code' => '5120', 'mapping_value' => 'Biaya Operasional Rapat-Rapat -> 5120'],
            ['legacy_code' => '5159', 'coa_code' => '5120', 'mapping_value' => 'Biaya Operasional Kegiatan -> 5120'],
            ['legacy_code' => '5167', 'coa_code' => '5120', 'mapping_value' => 'Biaya Perjalanan Dinas -> 5120'],
            ['legacy_code' => '5172', 'coa_code' => '5130', 'mapping_value' => 'Biaya Kontribusi ke PCNU -> 5130'],
            ['legacy_code' => '5174', 'coa_code' => '5120', 'mapping_value' => 'Fit & Propertest -> 5120'],
        ];
    }
}
