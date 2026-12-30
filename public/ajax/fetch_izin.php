<?php
header('Content-Type: application/json; charset=utf-8');

try {
    require_once '../../config/database.php';

    // ===== PARAMETER =====
    $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
    $search = trim($_GET['search'] ?? '');
    $tahun = $_GET['tahun'] ?? '';
    $bulan = $_GET['bulan'] ?? '';
    $startDate = trim($_GET['start_date'] ?? '');
    $endDate = trim($_GET['end_date'] ?? '');
    $status = $_GET['status'] ?? '';
    $tab = $_GET['tab'] ?? 'masuk';

    // Validasi format tanggal YYYY-MM-DD
    if ($startDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        $startDate = '';
    }
    if ($endDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        $endDate = '';
    }

    $limit = 10;
    $offset = ($page - 1) * $limit;

    // ===== BASE QUERY =====
    $baseSql = "
        FROM tb_izin
        WHERE 1=1
    ";

    $params = [];

    if ($tab === 'dashboard') {
        $monthNames = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
        ];

        $dateColMasuk = "DATE(tgl)";
        $dateColKeluar = "DATE(COALESCE(tgl_balasan, tgl))";
        $dateColEffective = "DATE(CASE WHEN status IN (2,4,6) THEN COALESCE(tgl_balasan, tgl) ELSE tgl END)";

        $filterMasuk = '';
        $filterKeluar = '';
        $filterAll = '';
        $paramsMasuk = [];
        $paramsKeluar = [];
        $paramsAll = [];

        if ($startDate !== '') {
            $filterMasuk .= " AND $dateColMasuk >= ?";
            $paramsMasuk[] = $startDate;

            $filterKeluar .= " AND $dateColKeluar >= ?";
            $paramsKeluar[] = $startDate;

            $filterAll .= " AND $dateColEffective >= ?";
            $paramsAll[] = $startDate;
        }

        if ($endDate !== '') {
            $filterMasuk .= " AND $dateColMasuk <= ?";
            $paramsMasuk[] = $endDate;

            $filterKeluar .= " AND $dateColKeluar <= ?";
            $paramsKeluar[] = $endDate;

            $filterAll .= " AND $dateColEffective <= ?";
            $paramsAll[] = $endDate;
        }

        // ===== CHART GROUPING BERDASARKAN RENTANG TANGGAL =====
        $labels = [];
        $masukSeries = [];
        $keluarSeries = [];

        if ($startDate !== '' && $endDate !== '' && $startDate <= $endDate) {
            $dtStart = new DateTime($startDate);
            $dtEnd = new DateTime($endDate);
            $daysDiff = (int) $dtStart->diff($dtEnd)->days;
            $sameYear = ($dtStart->format('Y') === $dtEnd->format('Y'));

            if ($daysDiff <= 31) {
                // Grouping harian untuk rentang <= 31 hari
                $masukMap = [];
                $keluarMap = [];

                $stmtMasuk = $conn->prepare("SELECT $dateColMasuk AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (1,3,5) $filterMasuk GROUP BY bucket");
                $stmtMasuk->execute($paramsMasuk);
                while ($row = $stmtMasuk->fetch(PDO::FETCH_ASSOC)) {
                    $masukMap[$row['bucket']] = (int) $row['total'];
                }

                $stmtKeluar = $conn->prepare("SELECT $dateColKeluar AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (2,4,6) $filterKeluar GROUP BY bucket");
                $stmtKeluar->execute($paramsKeluar);
                while ($row = $stmtKeluar->fetch(PDO::FETCH_ASSOC)) {
                    $keluarMap[$row['bucket']] = (int) $row['total'];
                }

                $cursor = clone $dtStart;
                while ($cursor <= $dtEnd) {
                    $key = $cursor->format('Y-m-d');
                    $mIdx = (int) $cursor->format('n');
                    $labels[] = $cursor->format('d') . ' ' . $monthNames[$mIdx] . ($sameYear ? '' : ' ' . $cursor->format('y'));
                    $masukSeries[] = $masukMap[$key] ?? 0;
                    $keluarSeries[] = $keluarMap[$key] ?? 0;
                    $cursor->modify('+1 day');
                }
            } else {
                // Grouping bulanan (YYYY-MM) dalam rentang tanggal
                $masukMap = [];
                $keluarMap = [];

                $stmtMasuk = $conn->prepare("SELECT DATE_FORMAT($dateColMasuk, '%Y-%m') AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (1,3,5) $filterMasuk GROUP BY bucket");
                $stmtMasuk->execute($paramsMasuk);
                while ($row = $stmtMasuk->fetch(PDO::FETCH_ASSOC)) {
                    $masukMap[$row['bucket']] = (int) $row['total'];
                }

                $stmtKeluar = $conn->prepare("SELECT DATE_FORMAT($dateColKeluar, '%Y-%m') AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (2,4,6) $filterKeluar GROUP BY bucket");
                $stmtKeluar->execute($paramsKeluar);
                while ($row = $stmtKeluar->fetch(PDO::FETCH_ASSOC)) {
                    $keluarMap[$row['bucket']] = (int) $row['total'];
                }

                $cursor = new DateTime($dtStart->format('Y-m-01'));
                $endMonth = new DateTime($dtEnd->format('Y-m-01'));
                while ($cursor <= $endMonth) {
                    $key = $cursor->format('Y-m');
                    $mIdx = (int) $cursor->format('n');
                    $labels[] = $monthNames[$mIdx] . ($sameYear ? '' : ' ' . $cursor->format('Y'));
                    $masukSeries[] = $masukMap[$key] ?? 0;
                    $keluarSeries[] = $keluarMap[$key] ?? 0;
                    $cursor->modify('+1 month');
                }
            }
        } elseif ($startDate !== '' || $endDate !== '') {
            // Hanya salah satu tanggal diisi -> group by bulan (YYYY-MM) dari data yang cocok
            $masukMap = [];
            $keluarMap = [];
            $buckets = [];

            $stmtMasuk = $conn->prepare("SELECT DATE_FORMAT($dateColMasuk, '%Y-%m') AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (1,3,5) $filterMasuk GROUP BY bucket ORDER BY bucket ASC");
            $stmtMasuk->execute($paramsMasuk);
            while ($row = $stmtMasuk->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['bucket'])) {
                    $masukMap[$row['bucket']] = (int) $row['total'];
                    $buckets[$row['bucket']] = true;
                }
            }

            $stmtKeluar = $conn->prepare("SELECT DATE_FORMAT($dateColKeluar, '%Y-%m') AS bucket, COUNT(*) AS total FROM tb_izin WHERE status IN (2,4,6) $filterKeluar GROUP BY bucket ORDER BY bucket ASC");
            $stmtKeluar->execute($paramsKeluar);
            while ($row = $stmtKeluar->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['bucket'])) {
                    $keluarMap[$row['bucket']] = (int) $row['total'];
                    $buckets[$row['bucket']] = true;
                }
            }

            $sortedBuckets = array_keys($buckets);
            sort($sortedBuckets);

            if (empty($sortedBuckets)) {
                $refDate = $startDate !== '' ? $startDate : $endDate;
                $dtRef = new DateTime($refDate);
                $mIdx = (int) $dtRef->format('n');
                $labels[] = $monthNames[$mIdx] . ' ' . $dtRef->format('Y');
                $masukSeries[] = 0;
                $keluarSeries[] = 0;
            } else {
                foreach ($sortedBuckets as $ym) {
                    [$y, $m] = explode('-', $ym);
                    $labels[] = $monthNames[(int) $m] . ' ' . $y;
                    $masukSeries[] = $masukMap[$ym] ?? 0;
                    $keluarSeries[] = $keluarMap[$ym] ?? 0;
                }
            }
        } else {
            // Tanpa filter tanggal -> tampilkan agregasi 12 bulan (Jan - Des)
            $masukCounts = array_fill(1, 12, 0);
            $keluarCounts = array_fill(1, 12, 0);

            $stmtMasuk = $conn->prepare("SELECT MONTH(tgl) AS month, COUNT(*) AS total FROM tb_izin WHERE status IN (1,3,5) GROUP BY MONTH(tgl)");
            $stmtMasuk->execute();
            while ($row = $stmtMasuk->fetch(PDO::FETCH_ASSOC)) {
                $month = (int) $row['month'];
                if ($month >= 1 && $month <= 12) {
                    $masukCounts[$month] = (int) $row['total'];
                }
            }

            $stmtKeluar = $conn->prepare("SELECT MONTH(COALESCE(tgl_balasan, tgl)) AS month, COUNT(*) AS total FROM tb_izin WHERE status IN (2,4,6) GROUP BY MONTH(COALESCE(tgl_balasan, tgl))");
            $stmtKeluar->execute();
            while ($row = $stmtKeluar->fetch(PDO::FETCH_ASSOC)) {
                $month = (int) $row['month'];
                if ($month >= 1 && $month <= 12) {
                    $keluarCounts[$month] = (int) $row['total'];
                }
            }

            $labels = array_values($monthNames);
            $masukSeries = array_values($masukCounts);
            $keluarSeries = array_values($keluarCounts);
        }

        // ===== SUMMARY COUNTS (TERFILTER SESUAI RENTANG TANGGAL) =====

        // Surat masuk (1,3,5)
        $stmtTotalMasuk = $conn->prepare("SELECT COUNT(*) FROM tb_izin WHERE status IN (1,3,5) $filterMasuk");
        $stmtTotalMasuk->execute($paramsMasuk);
        $totalMasuk = (int) $stmtTotalMasuk->fetchColumn();

        // Surat balasan (2,4,6)
        $stmtTotalKeluar = $conn->prepare("SELECT COUNT(*) FROM tb_izin WHERE status IN (2,4,6) $filterKeluar");
        $stmtTotalKeluar->execute($paramsKeluar);
        $totalKeluar = (int) $stmtTotalKeluar->fetchColumn();

        // Total user unik (berdasarkan NIK)
        $stmtUser = $conn->prepare("SELECT COUNT(DISTINCT nik) FROM tb_izin WHERE nik IS NOT NULL AND nik != '' $filterAll");
        $stmtUser->execute($paramsAll);
        $totalUser = (int) $stmtUser->fetchColumn();

        // ===== WA STATUS (TERFILTER SESUAI RENTANG TANGGAL) =====
        $stmtWa = $conn->prepare("
            SELECT 
                COALESCE(SUM(CASE 
                        WHEN (wa_status = 'sent')
                        AND status IN (2,4,6) 
                        THEN 1 
                        ELSE 0 
                    END
                ), 0) as sent,
                COALESCE(SUM(CASE 
                        WHEN (wa_status = 'pending' OR wa_status IS NULL) 
                        AND status IN (2,4,6)
                        THEN 1 
                        ELSE 0 
                    END
                ), 0) as pending,
                COALESCE(SUM(CASE 
                        WHEN (wa_status = 'failed')
                        AND status IN (2,4,6) 
                        THEN 1 
                        ELSE 0 
                    END
                ), 0) as failed
            FROM tb_izin
            WHERE 1=1 $filterKeluar
        ");
        $stmtWa->execute($paramsKeluar);
        $wa = $stmtWa->fetch(PDO::FETCH_ASSOC);

        // ===== STATUS 1-6 (TERFILTER SESUAI RENTANG TANGGAL) =====
        $stmtStatus = $conn->prepare("
            SELECT status, COUNT(*) as total 
            FROM tb_izin 
            WHERE 1=1 $filterAll
            GROUP BY status
        ");
        $stmtStatus->execute($paramsAll);

        $statusCounts = array_fill(1, 6, 0);
        while ($row = $stmtStatus->fetch(PDO::FETCH_ASSOC)) {
            $statusKey = (int) $row['status'];
            if ($statusKey >= 1 && $statusKey <= 6) {
                $statusCounts[$statusKey] = (int) $row['total'];
            }
        }

        $totalSurat = $totalMasuk + $totalKeluar;
        $persenSelesai = $totalSurat > 0 ? round(($totalKeluar / $totalSurat) * 100, 1) : 0;

        echo json_encode([
            'success' => true,
            'data' => [
                'labels' => $labels,
                'masuk' => $masukSeries,
                'keluar' => $keluarSeries,
                'period' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ],
                'summary' => [
                    'total' => $totalSurat,
                    'masuk' => $totalMasuk,
                    'keluar' => $totalKeluar,
                    'persen_selesai' => $persenSelesai,
                    'user' => $totalUser
                ],
                'wa' => [
                    'sent' => (int) ($wa['sent'] ?? 0),
                    'pending' => (int) ($wa['pending'] ?? 0),
                    'failed' => (int) ($wa['failed'] ?? 0)
                ],
                'status' => $statusCounts
            ]
        ]);
        return;
    }

    // ===== LOGIKA TAB (PEMBAGIAN TABEL) =====
    if ($tab === 'balasan') {
        $baseSql .= " AND status IN (2,4,6)";
    } else {
        $baseSql .= " AND status NOT IN (2,4,6)";
    }

    // ===== FILTER TAHUN =====
    if ($tahun !== '') {
        $baseSql .= " AND YEAR(tgl) = ?";
        $params[] = $tahun;
    }

    // ===== FILTER BULAN =====
    if ($bulan !== '' && $bulan !== 'all') {
        $baseSql .= " AND MONTH(tgl) = ?";
        $params[] = $bulan;
    }

    // ===== FILTER STATUS =====
    if ($status !== '') {
        $baseSql .= " AND status = ?";
        $params[] = $status;
    }

    // ===== FILTER SEARCH =====
    if ($search !== '') {
        $baseSql .= " AND (id LIKE ? OR nama LIKE ? OR nik LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }

    // ===== HITUNG TOTAL DATA =====
    $stmtCount = $conn->prepare("SELECT COUNT(*) $baseSql");
    $stmtCount->execute($params);
    $totalData = (int) $stmtCount->fetchColumn();
    $totalPages = ceil($totalData / $limit);

    // ===== AMBIL DATA =====
    $stmt = $conn->prepare("
        SELECT id, nik, nama, tlp, jenis_surat, tgl, file, keterangan, status, file_balasan, DATE_FORMAT(tgl_balasan, '%Y-%m-%d') AS tgl_balasan, wa_terkirim, wa_status, wa_response, wa_sent_at
        $baseSql
        ORDER BY tgl DESC
        LIMIT $limit OFFSET $offset
    ");
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ===== RESPONSE =====
    echo json_encode([
        'success' => true,
        'data' => $data,
        'pagination' => [
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalData' => $totalData
        ]
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'data' => [],
        'pagination' => [
            'currentPage' => 1,
            'totalPages' => 0,
            'totalData' => 0
        ]
    ]);
}