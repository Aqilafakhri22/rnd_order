<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class KaryawanSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('tb_karyawan')) {
            return;
        }

        $rows = [
            [2, 'Pujo Wiyanto', 'PWI', 2, 'none', null, null, '2024-12-26 13:41:49', '2025-03-13 16:33:39'],
            [3, 'Erlangga Suryatmaji', 'ESU', 3, 'rnd', null, null, '2024-12-26 13:41:49', '2025-12-15 07:23:19'],
            [4, 'Teguh Waluyo', 'TWA', 4, 'none', null, null, '2024-12-26 13:41:49', '2025-03-13 16:34:55'],
            [5, 'Latif Hafid Hidayat', 'LHH', 5, 'cro', null, null, '2024-12-26 13:41:50', '2025-01-15 16:47:34'],
            [6, 'Sumarli', 'SUM', 6, 'none', null, null, '2024-12-26 13:41:50', '2024-12-26 13:41:50'],
            [7, 'Rahmadiyono', 'RAH', 7, 'ppic', null, null, '2024-12-26 13:41:50', '2025-07-25 16:31:19'],
            [8, 'Juwita', 'JUW', 8, 'cro', null, null, '2024-12-26 13:41:51', '2025-01-16 18:06:20'],
            [9, 'Timbul Karyadi', 'TKA', 9, 'none', null, null, '2024-12-26 13:41:51', '2025-03-13 16:35:20'],
            [10, 'Kuncoro Ariwibowo', 'KAR', 10, 'ppic', null, null, '2024-12-26 13:41:51', '2025-07-27 13:30:50'],
            [11, 'Slamet Supriyadi', 'SSU', 11, 'ppic', null, null, '2024-12-26 13:41:51', '2025-07-27 13:31:01'],
            [12, 'Tri Bibit Santoso', 'TBS', 12, 'none', null, null, '2024-12-26 13:41:52', '2024-12-26 13:41:52'],
            [13, 'Imron Subhan Hakiim', 'ISH', 13, 'ppic', null, null, '2024-12-26 13:41:52', '2025-07-24 18:10:45'],
            [14, 'Wawan Setiawan', 'WSE', 14, 'none', null, null, '2024-12-26 13:41:52', '2025-03-13 16:36:14'],
            [15, 'Yuni Sunarto', 'YSU', 15, 'none', null, null, '2024-12-26 13:41:52', '2025-03-13 16:36:29'],
            [16, 'Mas Azis', 'MAZ', 16, 'none', null, null, '2024-12-26 13:41:53', '2025-03-13 16:36:37'],
            [17, 'Agus Eko Prasetyo', 'AEP', 17, 'cro', null, null, '2024-12-26 13:41:53', '2024-12-30 13:19:22'],
            [18, 'Jumaul Julianto', 'JJU', 18, 'none', null, null, '2024-12-26 13:41:53', '2025-03-13 16:36:44'],
            [19, 'Adik Bowo Susilo', 'ABS', 19, 'none', null, null, '2024-12-26 13:41:53', '2025-03-13 16:36:54'],
            [20, 'Nur Achmad', 'NAC', 20, 'none', null, null, '2024-12-26 13:41:54', '2026-04-07 03:35:13'],
            [21, 'Adit Dwijayanta', 'ADW', 21, 'ppic', null, null, '2024-12-26 13:41:54', '2025-07-27 13:31:32'],
            [22, 'Bintang Ricky Irawan', 'BRI', 22, 'none', null, null, '2024-12-26 13:41:54', '2025-03-13 16:37:24'],
            [23, 'Irfan Ikhsanudin', 'IIK', 23, 'cro', null, null, '2024-12-26 13:41:55', '2024-12-30 13:21:37'],
            [24, 'Aziz Madyan Asyhar', 'AMA', 24, 'none', null, null, '2024-12-26 13:41:55', '2025-03-13 16:37:40'],
            [25, 'Muhammad Amin Afandi', 'MAA', 25, 'cro', null, null, '2024-12-26 13:41:55', '2024-12-30 13:19:40'],
            [26, 'Iqbal Purqonul Hakim', 'IPH', 26, 'none', null, null, '2024-12-26 13:41:55', '2025-03-13 16:37:50'],
            [27, 'Zulfahmi Burhan Amali', 'ZBA', 27, 'none', null, null, '2024-12-26 13:41:56', '2025-03-13 16:38:00'],
            [28, 'Risky Tansha', 'RTA', 28, 'ppic-hpp', null, null, '2024-12-26 13:41:56', '2025-06-27 14:38:28'],
            [29, 'Faizal Rahman', 'FRA', 29, 'none', null, null, '2024-12-26 13:41:56', '2025-03-13 16:38:26'],
            [30, 'Muhamad Puguh Susanto', 'MPS', 30, 'pengiriman', null, null, '2024-12-26 13:41:56', '2025-07-23 19:33:25'],
            [31, 'Aziz Effendi', 'AEF', 31, 'none', null, null, '2024-12-26 13:41:57', '2025-03-13 16:38:50'],
            [32, 'Argo Prabowo', 'APR', 32, 'ppic', null, null, '2024-12-26 13:41:57', '2025-07-27 13:31:46'],
            [33, 'Ardhitya alfauzi', 'AAL', 33, 'none', null, null, '2024-12-26 13:41:57', '2025-03-13 16:39:06'],
            [34, 'Garry Ardy Kusuma Supriyadi', 'GAK', 34, 'none', null, null, '2024-12-26 13:41:57', '2025-03-13 16:39:20'],
            [35, 'Santoso', 'SAN', 35, 'none', null, null, '2024-12-26 13:41:58', '2025-03-13 16:39:30'],
            [36, 'Lulus Widagdo', 'LWI', 36, 'none', null, null, '2024-12-26 13:41:58', '2025-03-13 16:39:37'],
            [37, 'Galih Wisnu Brata', 'GWB', 37, 'none', null, null, '2024-12-26 13:41:58', '2024-12-26 13:41:58'],
            [38, 'Afif Ade Sukmawan', 'AAS', 38, 'none', null, null, '2024-12-26 13:41:59', '2025-03-13 16:40:02'],
            [39, 'Novianto Edi Prasetyo', 'NEP', 39, 'none', null, null, '2024-12-26 13:41:59', '2025-03-13 16:40:21'],
            [40, 'Rifki Arif Nugroho', 'RAN', 40, 'none', null, null, '2024-12-26 13:41:59', '2025-03-13 16:40:30'],
            [41, 'Wahyu', 'WAH', 41, 'none', null, null, '2024-12-26 13:41:59', '2025-03-13 16:40:59'],
            [42, 'Dika Maulana Kasbullah', 'DMK', 42, 'cro', null, null, '2024-12-26 13:42:00', '2024-12-30 13:20:05'],
            [43, 'Rio Kurnia Fortian', 'RKF', 43, 'rnd', null, null, '2024-12-26 13:42:00', '2025-12-15 07:23:30'],
            [44, 'Nur Mahsun Asqallany Ramadhan', 'NMA', 44, 'ppic', null, null, '2024-12-26 13:42:00', '2025-07-27 11:46:17'],
            [45, 'Ardhian Wahyu Nur Ridwan', 'AWN', 45, 'none', null, null, '2024-12-26 13:42:01', '2025-03-13 16:41:24'],
            [46, 'Bayu Maulidin', 'BMA', 46, 'none', null, null, '2024-12-26 13:42:01', '2025-03-13 16:41:37'],
            [47, 'Zaidan Naupal', 'ZNA', 47, 'none', null, null, '2024-12-26 13:42:01', '2025-03-13 16:41:43'],
            [48, 'Aulian Al Khalim', 'AAK', 48, 'cro', null, null, '2024-12-26 13:42:02', '2024-12-30 13:21:26'],
            [49, 'Aprelo Norrik Kisworo', 'ANK', 49, 'none', null, null, '2024-12-26 13:42:02', '2025-03-13 16:41:53'],
            [50, 'Indra Faisal Hikmawan', 'IFH', 50, 'cro', null, null, '2024-12-26 13:42:02', '2024-12-30 13:22:05'],
            [51, 'Ade Ryan Fajri', 'ARF', 51, 'desainer', null, null, '2024-12-26 13:42:03', '2024-12-26 13:42:03'],
            [52, 'Fajar Kholiq Al Chusen', 'FKA', 52, 'none', null, null, '2024-12-26 13:42:03', '2025-03-13 16:42:16'],
            [53, 'Dwi Bagus Saputro', 'DBS', 53, 'none', null, null, '2024-12-26 13:42:03', '2025-03-13 16:42:26'],
            [54, 'Muhammad Fathi', 'MFA', 54, 'desainer', null, null, '2024-12-26 13:42:04', '2024-12-26 13:42:04'],
            [55, 'Andika Adi Kresna', 'AAK', 55, 'cro', null, null, '2024-12-26 13:42:04', '2024-12-30 13:35:14'],
            [56, 'Hanif Pradana', 'HPR', 56, 'none', null, null, '2024-12-26 13:42:04', '2025-03-13 16:42:42'],
            [57, 'Hilmi rahmat hidayat', 'HRH', 57, 'none', null, null, '2024-12-26 13:42:05', '2025-03-13 16:42:52'],
            [58, 'Muhammad Rafli Fatkhurrozi', 'MRF', 58, 'none', null, null, '2024-12-26 13:42:05', '2025-03-13 16:43:00'],
            [59, 'Lucky Anjas Saputra', 'LAS', 59, 'desainer', null, null, '2024-12-26 13:42:05', '2024-12-26 13:42:05'],
            [60, 'Danu Akbar Pangestu', 'DAP', 60, 'none', null, null, '2024-12-26 13:42:05', '2025-03-13 16:43:12'],
            [61, 'Abdillah Faqin', 'AFA', 61, 'none', null, null, '2024-12-26 13:42:06', '2025-03-13 16:43:22'],
            [62, 'Afrian Zakaria Yitna Saputra', 'AZY', 62, 'none', null, null, '2024-12-26 13:42:06', '2025-03-13 16:43:32'],
            [63, 'Musthova Vicky Umarwan', 'MVU', 63, 'cro', null, null, '2024-12-26 13:42:06', '2024-12-30 13:20:16'],
            [64, 'Tedy Ardiyansah', 'TAR', 64, 'none', null, null, '2024-12-26 13:42:06', '2025-03-13 16:43:43'],
            [65, 'Muhammad Alfian Dwi Hartono', 'MAD', 65, 'cro', null, null, '2024-12-26 13:42:07', '2024-12-30 13:19:15'],
            [66, 'Imam Rofingudin', 'IRO', 66, 'none', null, null, '2024-12-26 13:42:07', '2025-03-13 16:43:59'],
            [67, 'Andri Bayu Septiawan', 'ABS', 67, 'none', null, null, '2024-12-26 13:42:07', '2025-03-13 16:44:12'],
            [68, 'Heri Arista', 'HAR', 68, 'none', null, null, '2024-12-26 13:42:08', '2025-03-13 16:44:21'],
            [69, 'Fitrah Rizki Romadhon', 'FRR', 69, 'cro', null, null, '2024-12-26 13:42:08', '2024-12-30 13:56:22'],
            [70, 'Ibnu Ahmad Fauzan', 'IAF', 70, 'none', null, null, '2024-12-26 13:42:08', '2025-03-13 16:44:40'],
            [71, 'Muhamad Ibnu Fauzi', 'MIF', 71, 'none', null, null, '2024-12-26 13:42:08', '2025-03-13 16:44:56'],
            [72, 'Frendi Johan Velik', 'FJV', 72, 'none', null, null, '2024-12-26 13:42:09', '2025-03-13 16:45:14'],
            [73, 'Muhammad Nur Rafiq', 'MNR', 73, 'none', null, null, '2024-12-26 13:42:09', '2025-03-13 16:45:26'],
            [74, 'Kevin Rista Arifin', 'KRA', 74, 'desainer', null, null, '2024-12-26 13:42:09', '2024-12-26 13:42:09'],
            [75, 'Mega Nurcahyo', 'MNU', 75, 'cro', null, null, '2024-12-26 13:42:09', '2024-12-30 13:21:50'],
            [76, 'Nasrul aditya rahman', 'NAR', 76, 'none', null, null, '2024-12-26 13:42:10', '2025-03-13 16:45:36'],
            [77, 'Eko Sulistyo', 'ESL', 77, 'none', null, null, '2024-12-26 13:42:10', '2025-03-13 16:45:46'],
            [78, 'Maulana Rifai', 'MRI', 78, 'desainer', null, null, '2024-12-26 13:42:10', '2024-12-26 13:42:10'],
            [79, 'Dwi Hartono', 'DHA', 79, 'none', null, null, '2024-12-26 13:42:10', '2025-03-13 16:45:55'],
            [80, 'Muhammad Syahrul Romadhon', 'MSR', 80, 'rnd', null, null, '2024-12-26 13:42:11', '2025-12-15 07:23:40'],
            [81, 'Agung Adi Anggoro', 'AAA', 81, 'none', null, null, '2024-12-26 13:42:11', '2025-03-13 16:46:04'],
            [82, 'Erik Setiawan', 'ESE', 82, 'none', null, null, '2024-12-26 13:42:11', '2025-03-13 16:46:13'],
            [83, 'Muhammad Rifqi Ardiansyah', 'MRA', 83, 'none', null, null, '2024-12-26 13:42:12', '2025-03-13 16:46:24'],
            [84, 'Mario Triadmaja', 'MTR', 84, 'none', null, null, '2024-12-26 13:42:12', '2025-03-13 16:46:36'],
            [85, 'Fabio Almayda', 'FAL', 85, 'ppic', null, null, '2024-12-26 13:42:12', '2025-07-31 12:30:31'],
            [86, 'Desainer Perbantuan', 'XYZ', 86, 'desainer', null, null, '2025-01-16 13:29:16', '2025-02-11 17:55:30'],
            [87, 'FGZ', 'FGZ', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [88, 'AKU', 'AKU', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [89, 'AFW', 'AFW', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [90, 'APZ', 'APZ', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [91, 'RAE', 'RAE', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [92, 'DKU', 'DKU', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [93, 'FBS', 'FBS', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [94, 'AAR', 'AAR', null, null, null, null, '2025-06-15 17:28:35', '2025-06-15 17:28:35'],
            [95, 'PPIC 1Souvenir', 'PPI', 88, 'ppic', null, null, '2025-07-21 18:13:04', '2025-07-21 18:13:04'],
            [97, 'Mukhlis Hidayat', 'MHI', 89, 'cro', null, null, '2025-11-25 19:50:50', '2025-11-25 19:50:50'],
            [98, 'Abiyyu Panggalih', 'APA', 91, 'none', null, null, '2026-02-16 02:24:43', '2026-02-16 02:24:43'],
            [99, 'Aqila Fakhri', 'AFO', 92, 'rnd', null, null, '2026-12-08 03:01:02', '2026-12-08 03:01:02'],
            [100, 'Maulia Andri Saputra', 'MAS', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [101, 'Muhammad Alvin Faturrohman', 'MAF', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [102, 'Naufal Alif Rahman Pangestu', 'NAP', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [103, 'Danish Mustafa Huda', 'DMH', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-25 04:04:56'],
            [104, 'Wisnu Wardana', 'WWA', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [105, 'Waskito Adijaya', 'WAD', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-25 03:50:30'],
            [106, 'Aditiya Dwi Saputra', 'ADS', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [107, 'Fiky Nur Setyawan', 'FNS', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [108, 'Doni', 'DON', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [109, 'Ardi Budiyanto', 'ABU', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [110, 'Muhammad Irsha Afrizal', 'MIA', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [111, 'Dandi Hermawan', 'DHE', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
            [112, 'Ahmad Hasanuddin', 'AHA', null, 'none', null, null, '2026-11-18 09:58:47', '2026-11-18 02:58:47'],
        ];

        $validUserIds = Schema::hasTable('users')
            ? DB::table('users')->pluck('id')->flip()
            : collect();

        $payload = array_map(function (array $row) use ($validUserIds): array {
            [$id, $name, $inisial, $userId, $role, $departemen, $status, $createdAt, $updatedAt] = $row;

            $safeUserId = ($userId !== null && $validUserIds->has($userId)) ? $userId : null;

            return [
                'id' => $id,
                'name' => $name,
                'inisial' => $inisial,
                'user_id' => $safeUserId,
                'role' => $role,
                'departemen' => $departemen,
                'status' => $status,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
        }, $rows);

        DB::table('tb_karyawan')->upsert(
            $payload,
            ['id'],
            ['name', 'inisial', 'user_id', 'role', 'departemen', 'status', 'updated_at']
        );

        DB::statement('ALTER TABLE `tb_karyawan` AUTO_INCREMENT = 113');
    }
}
