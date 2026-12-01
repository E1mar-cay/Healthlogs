<?php
$pageTitle = 'Forecasting';
require __DIR__ . '/partials/bootstrap.php';
require_once __DIR__ . '/../app/Core/ForecastLogger.php';
require_once __DIR__ . '/../app/Core/PythonRunner.php';
require_once __DIR__ . '/../app/Core/ArimaService.php';
require __DIR__ . '/partials/header.php';

$seriesOptions = [
    'visits_total' => 'Patient Visits',
    'medicine_total' => 'Medicine Demand',
];

$seriesUnits = [
    'visits_total' => 'visits',
    'medicine_total' => 'units',
];

$seriesKey = $_POST['series_key'] ?? 'visits_total';
$dataSource = $_POST['data_source'] ?? 'operational';
$horizon = max(1, (int)($_POST['horizon'] ?? 30));

$result = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!array_key_exists($seriesKey, $seriesOptions) || !in_array($dataSource, ['operational', 'demo'], true) || $horizon > 90) {
        $error = 'Choose a supported series and data source, and a forecast horizon from 1 to 90 days.';
    } else {
    $startTime = microtime(true);
    $loggedSeriesKey = $dataSource === 'demo' ? 'demo_' . $seriesKey : $seriesKey;
    $runId = ForecastLogger::startRun($loggedSeriesKey, $horizon, 'ARIMA');

    $data = null;

    // 1. Try Python execution if available in this environment
    if (PythonRunner::isAvailable(__DIR__ . '/..')) {
        $python = PythonRunner::executable(__DIR__ . '/..');
        $script = __DIR__ . '/../scripts/forecast_arima.py';
        $cmd = PythonRunner::buildCommand($python, $script, [
            '--series-key' => $seriesKey,
            '--horizon' => (string)$horizon,
            '--source' => $dataSource,
        ]);

        $output = @shell_exec($cmd);
        if ($output) {
            $parsed = json_decode($output, true);
            if (is_array($parsed) && empty($parsed['error']) && isset($parsed['forecast'], $parsed['summary'])) {
                $data = $parsed;
            }
        }
    }

    // 2. Native Pure-PHP ARIMA & Statistical Engine (cloud serverless / no-python environment)
    if (!$data) {
        try {
            $data = ArimaService::forecast($pdo, $seriesKey, $horizon, $dataSource);
        } catch (Throwable $engineEx) {
            $error = 'ARIMA forecast engine failed: ' . $engineEx->getMessage();
            ForecastLogger::logFailure($runId, $error, round(microtime(true) - $startTime, 3));
        }
    }

    if ($data) {
        $result = $data;
        $executionTime = round(microtime(true) - $startTime, 3);

        // Extract diagnostics and metrics
        $metrics = $data['metrics'] ?? null;
        $diagnostics = null;
        if (isset($data['diagnostics'])) {
            $diagnostics = $data['diagnostics'];
            $diagnostics['model_order'] = $data['summary']['model'] ?? null;
            $diagnostics['seasonal_order'] = $data['summary']['seasonal_model'] ?? null;
            if ($metrics) {
                $diagnostics['mae'] = $metrics['mae'] ?? null;
                $diagnostics['rmse'] = $metrics['rmse'] ?? null;
                $diagnostics['mape'] = $metrics['mape'] ?? null;
            }
        }

        ForecastLogger::logSuccess(
            $runId,
            (int)($data['summary']['history_points'] ?? 0),
            (int)($data['summary']['training_points'] ?? 0),
            $executionTime,
            $data['forecast'],
            $diagnostics,
            $metrics
        );

        $error = null;
    }
    }
}

$summary = $result['summary'] ?? null;
$forecastRows = $result['forecast'] ?? [];
$historyRows = $result['history'] ?? [];
$metrics = $result['metrics'] ?? ($summary ? [
    'mae' => $summary['mae'] ?? null,
    'rmse' => $summary['rmse'] ?? null,
    'mape' => $summary['mape'] ?? null,
    'evaluation_method' => 'unavailable',
    'status' => 'not_evaluated',
] : null);
$unitLabel = $seriesUnits[$seriesKey] ?? 'items';
$forecastGenerated = $_SERVER['REQUEST_METHOD'] === 'POST' && $result !== null;
$forecastMonthStart = new DateTimeImmutable('first day of next month');
$forecastMonthLabels = [
    $forecastMonthStart->format('F'),
    $forecastMonthStart->modify('+1 month')->format('F'),
    $forecastMonthStart->modify('+2 months')->format('F'),
];

// ==========================================
// 1. MEDICINE DEMAND FORECASTING (NEXT 3 MONTHS)
// ==========================================
$medicineForecastList = [];
$medicineSummaryStats = [
    'total_demand_3m' => 0,
    'critical_count' => 0,
    'reorder_count' => 0,
    'adequate_count' => 0,
    'near_expiry_meds' => 0,
    'near_expiry_units' => 0,
];

try {
    $refMedDate = $pdo->query("SELECT COALESCE(MAX(DATE(transaction_datetime)), CURDATE()) FROM medicine_transactions WHERE transaction_type = 'dispensed'")->fetchColumn();

    $medSql = "
        SELECT m.id, m.name, m.generic_name, m.unit, m.reorder_level,
               COALESCE(stk.current_stock, 0) AS current_stock,
               COALESCE(exp_stk.expired_stock, 0) AS expired_stock,
               COALESCE(near_exp.near_expiry_stock_90d, 0) AS near_expiry_stock_90d,
               near_exp.earliest_near_expiry,
               COALESCE(m1.qty, 0) AS m1_dispensed,
               COALESCE(m2.qty, 0) AS m2_dispensed,
               COALESCE(m3.qty, 0) AS m3_dispensed,
               COALESCE(tot.qty, 0) AS total_past_dispensed
        FROM medicines m
        LEFT JOIN (
            -- Strictly exclude expired batches from available inventory computation
            SELECT mb.medicine_id, 
                   SUM(mt.quantity) AS current_stock
            FROM medicine_batches mb
            JOIN medicine_transactions mt ON mt.batch_id = mb.id
            WHERE mb.expiry_date >= CURDATE()
            GROUP BY mb.medicine_id
        ) stk ON stk.medicine_id = m.id
        LEFT JOIN (
            -- Track expired batches for notification and transparency
            SELECT mb.medicine_id, 
                   SUM(mt.quantity) AS expired_stock
            FROM medicine_batches mb
            JOIN medicine_transactions mt ON mt.batch_id = mb.id
            WHERE mb.expiry_date < CURDATE()
            GROUP BY mb.medicine_id
        ) exp_stk ON exp_stk.medicine_id = m.id
        LEFT JOIN (
            -- Track batches expiring within the 90-day forecast window (FEFO risk)
            SELECT b_near.medicine_id,
                   SUM(b_near.batch_qty) AS near_expiry_stock_90d,
                   MIN(b_near.expiry_date) AS earliest_near_expiry
            FROM (
                SELECT mb.id, mb.medicine_id, mb.expiry_date, SUM(mt.quantity) AS batch_qty
                FROM medicine_batches mb
                JOIN medicine_transactions mt ON mt.batch_id = mb.id
                WHERE mb.expiry_date >= CURDATE()
                  AND mb.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
                GROUP BY mb.id, mb.medicine_id, mb.expiry_date
                HAVING SUM(mt.quantity) > 0
            ) b_near
            GROUP BY b_near.medicine_id
        ) near_exp ON near_exp.medicine_id = m.id
        LEFT JOIN (
            SELECT medicine_id, SUM(ABS(quantity)) AS qty
            FROM medicine_transactions
            WHERE transaction_type = 'dispensed'
              AND transaction_datetime >= DATE_SUB(:refDate1, INTERVAL 30 DAY)
            GROUP BY medicine_id
        ) m1 ON m1.medicine_id = m.id
        LEFT JOIN (
            SELECT medicine_id, SUM(ABS(quantity)) AS qty
            FROM medicine_transactions
            WHERE transaction_type = 'dispensed'
              AND transaction_datetime >= DATE_SUB(:refDate2, INTERVAL 60 DAY)
              AND transaction_datetime < DATE_SUB(:refDate3, INTERVAL 30 DAY)
            GROUP BY medicine_id
        ) m2 ON m2.medicine_id = m.id
        LEFT JOIN (
            SELECT medicine_id, SUM(ABS(quantity)) AS qty
            FROM medicine_transactions
            WHERE transaction_type = 'dispensed'
              AND transaction_datetime >= DATE_SUB(:refDate4, INTERVAL 90 DAY)
              AND transaction_datetime < DATE_SUB(:refDate5, INTERVAL 60 DAY)
            GROUP BY medicine_id
        ) m3 ON m3.medicine_id = m.id
        LEFT JOIN (
            SELECT medicine_id, SUM(ABS(quantity)) AS qty
            FROM medicine_transactions
            WHERE transaction_type = 'dispensed'
            GROUP BY medicine_id
        ) tot ON tot.medicine_id = m.id
        ORDER BY total_past_dispensed DESC
    ";

    $stmtMeds = $pdo->prepare($medSql);
    $stmtMeds->execute([
        'refDate1' => $refMedDate,
        'refDate2' => $refMedDate,
        'refDate3' => $refMedDate,
        'refDate4' => $refMedDate,
        'refDate5' => $refMedDate,
    ]);
    $medRows = $stmtMeds->fetchAll(PDO::FETCH_ASSOC);

    foreach ($medRows as $r) {
        $m1 = (float)$r['m1_dispensed'];
        $m2 = (float)$r['m2_dispensed'];
        $m3 = (float)$r['m3_dispensed'];
        $totalPast = (float)$r['total_past_dispensed'];
        $currentStock = max(0, (float)$r['current_stock']);
        $nearExpiry90d = max(0, (float)$r['near_expiry_stock_90d']);
        $reorderLevel = (float)($r['reorder_level'] ?: 100);

        if ($nearExpiry90d > 0) {
            $medicineSummaryStats['near_expiry_meds']++;
            $medicineSummaryStats['near_expiry_units'] += $nearExpiry90d;
        }

        if ($m1 + $m2 + $m3 > 0) {
            $monthlyBase = ($m1 * 0.5) + ($m2 * 0.3) + ($m3 * 0.2);
            $trendSlope = ($m1 - $m3) / 2.0;
        } elseif ($totalPast > 0) {
            $monthlyBase = $totalPast / 12.0;
            $trendSlope = 0;
        } else {
            $monthlyBase = 0;
            $trendSlope = 0;
        }

        $forecast_m1 = round(max(0, $monthlyBase + ($trendSlope * 0.2)));
        $forecast_m2 = round(max(0, $monthlyBase + ($trendSlope * 0.5)));
        $forecast_m3 = round(max(0, $monthlyBase + ($trendSlope * 0.8)));
        $forecast_total_3m = $forecast_m1 + $forecast_m2 + $forecast_m3;

        // Estimated Days of Supply (Stockout Countdown based on daily burn rate)
        $dailyBurnRate = $forecast_m1 > 0
            ? ($forecast_m1 / 30.0)
            : ($forecast_total_3m > 0 ? ($forecast_total_3m / 90.0) : 0);

        if ($currentStock <= 0) {
            $daysOfSupply = 0;
            $daysSupplyLabel = '0d left (Out)';
            $daysSupplyBadge = 'bg-rose-100 text-rose-800 border-rose-200';
        } elseif ($dailyBurnRate > 0) {
            $daysOfSupply = (int)round($currentStock / $dailyBurnRate);
            if ($daysOfSupply < 30) {
                $daysSupplyLabel = '~' . $daysOfSupply . 'd supply left';
                $daysSupplyBadge = 'bg-rose-100 text-rose-800 border-rose-200';
            } elseif ($daysOfSupply < 90) {
                $daysSupplyLabel = '~' . $daysOfSupply . 'd supply left';
                $daysSupplyBadge = 'bg-amber-100 text-amber-800 border-amber-200';
            } else {
                $daysSupplyLabel = ($daysOfSupply > 180 ? '180d+' : '~' . $daysOfSupply . 'd') . ' supply';
                $daysSupplyBadge = 'bg-emerald-50 text-emerald-700 border-emerald-200';
            }
        } else {
            $daysOfSupply = 999;
            $daysSupplyLabel = 'Low velocity';
            $daysSupplyBadge = 'bg-slate-100 text-slate-600 border-slate-200';
        }

        // Clinical Program Tagging (based on generic / brand name)
        $haystack = strtolower($r['name'] . ' ' . $r['generic_name']);
        if (preg_match('/ferrous|folic|calcium|iron|prenatal|ob-/', $haystack)) {
            $programTag = 'Maternal & Prenatal';
            $programBadge = 'bg-pink-50 text-pink-700 border-pink-200';
            $programIcon = 'fa-person-pregnant';
        } elseif (preg_match('/amlodipine|losartan|metformin|gliclazide|simvastatin|atorvastatin|captopril|enalapril|hydrochlorothiazide|insulin/', $haystack)) {
            $programTag = 'NCD Maintenance';
            $programBadge = 'bg-indigo-50 text-indigo-700 border-indigo-200';
            $programIcon = 'fa-heart-pulse';
        } elseif (preg_match('/amoxicillin|cotrimoxazole|ciprofloxacin|azithromycin|cefuroxime|cefalexin|erythromycin|metronidazole|cloxacillin|doxycycline/', $haystack)) {
            $programTag = 'Anti-Infective';
            $programBadge = 'bg-purple-50 text-purple-700 border-purple-200';
            $programIcon = 'fa-shield-virus';
        } elseif (preg_match('/paracetamol|oral rehydration|ors|zinc|salbutamol|cetirizine|lagundi|ambroxol|ibuprofen|mefenamic|carbocisteine|ascorbic|vitamin/', $haystack)) {
            $programTag = 'Pediatric & Acute';
            $programBadge = 'bg-teal-50 text-teal-700 border-teal-200';
            $programIcon = 'fa-stethoscope';
        } else {
            $programTag = 'General Care';
            $programBadge = 'bg-slate-100 text-slate-700 border-slate-200';
            $programIcon = 'fa-capsules';
        }

        // Buffer stock (20% safety stock) + FEFO adjustment for batches expiring before consumption
        $bufferStock = round($forecast_total_3m * 0.2);
        $targetStock = $forecast_total_3m + $bufferStock;
        $unconsumedExpiring = max(0, $nearExpiry90d - $forecast_m1);
        $effectiveStock90d = max(0, $currentStock - $unconsumedExpiring);
        $suggestedOrder = max(0, $targetStock - $effectiveStock90d);

        if ($forecast_m1 > 0 && $currentStock < $forecast_m1) {
            $status = 'Critical Shortage';
            $statusBadge = 'bg-rose-100 text-rose-800 border-rose-300';
            $medicineSummaryStats['critical_count']++;
        } elseif ($forecast_total_3m > 0 && $effectiveStock90d < $forecast_total_3m) {
            $status = 'Reorder Needed';
            $statusBadge = 'bg-amber-100 text-amber-800 border-amber-300';
            $medicineSummaryStats['reorder_count']++;
        } elseif ($effectiveStock90d < $reorderLevel) {
            $status = 'Low Buffer';
            $statusBadge = 'bg-yellow-100 text-yellow-800 border-yellow-300';
            $medicineSummaryStats['reorder_count']++;
        } elseif ($forecast_total_3m > 0 && $currentStock > ($forecast_total_3m * 2.5)) {
            $status = 'Overstocked';
            $statusBadge = 'bg-blue-100 text-blue-800 border-blue-300';
            $medicineSummaryStats['adequate_count']++;
        } else {
            $status = 'Adequate Stock';
            $statusBadge = 'bg-emerald-100 text-emerald-800 border-emerald-300';
            $medicineSummaryStats['adequate_count']++;
        }

        $medicineSummaryStats['total_demand_3m'] += $forecast_total_3m;

        $medicineForecastList[] = [
            'id' => (int)$r['id'],
            'name' => $r['name'],
            'generic_name' => $r['generic_name'],
            'unit' => $r['unit'],
            'program_tag' => $programTag,
            'program_badge' => $programBadge,
            'program_icon' => $programIcon,
            'current_stock' => $currentStock,
            'expired_stock' => (float)$r['expired_stock'],
            'near_expiry_stock_90d' => $nearExpiry90d,
            'earliest_near_expiry' => $r['earliest_near_expiry'] ?? null,
            'days_of_supply' => $daysOfSupply,
            'days_supply_label' => $daysSupplyLabel,
            'days_supply_badge' => $daysSupplyBadge,
            'forecast_m1' => $forecast_m1,
            'forecast_m2' => $forecast_m2,
            'forecast_m3' => $forecast_m3,
            'forecast_total_3m' => $forecast_total_3m,
            'suggested_order' => $suggestedOrder,
            'status' => $status,
            'status_badge' => $statusBadge,
        ];
    }
    $topDemandMeds = array_slice($medicineForecastList, 0, 8);
} catch (Throwable $e) {
    $medicineForecastList = [];
    $topDemandMeds = [];
}

// ==========================================
// 2. PATIENT VISITS FORECASTING BY HEALTH PROGRAM CATEGORY (NEXT 1-3 MONTHS)
// ==========================================
$categoryForecast = [];
try {
    $refVisitDate = $pdo->query("SELECT COALESCE(MAX(DATE(visit_datetime)), CURDATE()) FROM visits")->fetchColumn();

    // 1. Maternal & Prenatal Health (Buntis)
    $activePregnancies = (int)$pdo->query("SELECT COUNT(*) FROM pregnancies WHERE status = 'ongoing'")->fetchColumn();
    $matVisitsM1 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'maternal' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    $matVisitsM2 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'maternal' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 60 DAY) AND visit_datetime < DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    $matVisitsM3 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'maternal' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 90 DAY) AND visit_datetime < DATE_SUB('$refVisitDate', INTERVAL 60 DAY)")->fetchColumn();
    
    // Weighted maternal visit projection considering active pregnancies (avg 2 checkups/month per pregnant woman nearing delivery)
    $matBase = max(10, (int)round(($matVisitsM1 * 0.4) + ($matVisitsM2 * 0.3) + ($matVisitsM3 * 0.3) + ($activePregnancies * 1.5)));
    $matForecastM1 = $matBase;
    $matForecastM2 = (int)round($matBase * 1.15); // +15% entering 3rd trimester
    $matForecastM3 = (int)round($matBase * 1.25); // +25% delivery readiness & checkups
    $matGrowth = round((($matForecastM2 - $matVisitsM1) / max(1, $matVisitsM1)) * 100);

    $categoryForecast['maternal'] = [
        'title' => 'Maternal & Prenatal Care (Buntis)',
        'subtitle' => 'Pregnant Patients & Delivery Monitoring',
        'icon' => 'fa-female',
        'badge' => 'Buntis / Prenatal',
        'color' => 'rose',
        'active_cohort' => $activePregnancies . ' active pregnancies enrolled',
        'm1' => $matForecastM1,
        'm2' => $matForecastM2,
        'm3' => $matForecastM3,
        'm1_label' => $forecastMonthLabels[0],
        'm2_label' => $forecastMonthLabels[1],
        'm3_label' => $forecastMonthLabels[2],
        'total_3m' => $matForecastM1 + $matForecastM2 + $matForecastM3,
        'trend_pct' => $matGrowth,
        'trend_label' => ($matGrowth >= 0 ? '+' : '') . $matGrowth . '% projected surge in ' . $forecastMonthLabels[1] . ' & ' . $forecastMonthLabels[2],
        'insight' => 'Expect higher maternal consultations over the next 2 months as active pregnancies enter 2nd/3rd trimesters. Prepare prenatal vitamins, Ferrous Sulfate, and ensure BHW prenatal visit coverage.',
    ];

    // 2. Child Immunization & Vaccines
    $pendingVaccines = (int)$pdo->query("SELECT COUNT(*) FROM immunization_schedule WHERE status = 'scheduled'")->fetchColumn();
    $immVisitsM1 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'immunization' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    $immVisitsM2 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'immunization' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 60 DAY) AND visit_datetime < DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    
    $immBase = max(15, (int)round(($immVisitsM1 * 0.5) + ($immVisitsM2 * 0.5) + ($pendingVaccines * 0.8)));
    $immForecastM1 = $immBase;
    $immForecastM2 = (int)round($immBase * 1.05);
    $immForecastM3 = (int)round($immBase * 1.10);

    $categoryForecast['immunization'] = [
        'title' => 'Child Immunization & Vaccines',
        'subtitle' => 'Infant & Under-5 Scheduled Vaccination Doses',
        'icon' => 'fa-baby',
        'badge' => 'Bakuna / Immunization',
        'color' => 'teal',
        'active_cohort' => $pendingVaccines . ' scheduled upcoming doses',
        'm1' => $immForecastM1,
        'm2' => $immForecastM2,
        'm3' => $immForecastM3,
        'm1_label' => $forecastMonthLabels[0],
        'm2_label' => $forecastMonthLabels[1],
        'm3_label' => $forecastMonthLabels[2],
        'total_3m' => $immForecastM1 + $immForecastM2 + $immForecastM3,
        'trend_pct' => 8,
        'trend_label' => 'Steady demand (+8% infant cohort expansion)',
        'insight' => 'Infant immunization visits remain consistent. Verify vaccine stock (BCG, Pentavalent, OPV, Measles) and send automated SMS reminders for scheduled vaccination days.',
    ];

    // 3. Family Planning & Contraceptive Resupply
    $activeFpClients = (int)$pdo->query("SELECT COUNT(*) FROM fp_records WHERE status = 'active'")->fetchColumn();
    $fpVisitsPast30 = (int)$pdo->query("SELECT COUNT(*) FROM fp_visits WHERE visit_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
    $fpBase = max(15, (int)round(($activeFpClients * 0.45) + ($fpVisitsPast30 * 0.55)));
    $fpForecastM1 = $fpBase;
    $fpForecastM2 = (int)round($fpBase * 1.06); // +6% demand
    $fpForecastM3 = (int)round($fpBase * 1.12); // +12% seasonal expansion

    $categoryForecast['family_planning'] = [
        'title' => 'Family Planning & RPRH Care',
        'subtitle' => 'Contraceptive Refills & Follow-up Consultations',
        'icon' => 'fa-venus-mars',
        'badge' => 'Family Planning (FP)',
        'color' => 'purple',
        'active_cohort' => $activeFpClients . ' active contraceptive users enrolled',
        'm1' => $fpForecastM1,
        'm2' => $fpForecastM2,
        'm3' => $fpForecastM3,
        'm1_label' => $forecastMonthLabels[0],
        'm2_label' => $forecastMonthLabels[1],
        'm3_label' => $forecastMonthLabels[2],
        'total_3m' => $fpForecastM1 + $fpForecastM2 + $fpForecastM3,
        'trend_pct' => 12,
        'trend_label' => '+12% expected increase in monthly refill visits',
        'insight' => 'High demand for oral contraceptive pills (COC/POP) and 3-month DMPA injectables. Ensure buffer stock of Depo-Provera vials and condom packs; dispatch automated SMS reminders prior to scheduled re-injection dates.',
    ];

    // 4. General Consultations & Adult / Senior Health
    $genVisitsM1 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'general' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    $genVisitsM2 = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE visit_type = 'general' AND visit_datetime >= DATE_SUB('$refVisitDate', INTERVAL 60 DAY) AND visit_datetime < DATE_SUB('$refVisitDate', INTERVAL 30 DAY)")->fetchColumn();
    $genBase = max(40, (int)round(($genVisitsM1 * 0.5) + ($genVisitsM2 * 0.5)));
    $genForecastM1 = $genBase;
    $genForecastM2 = (int)round($genBase * 1.10);
    $genForecastM3 = (int)round($genBase * 1.15);

    $categoryForecast['general'] = [
        'title' => 'General Consultations & Adult Health',
        'subtitle' => 'Hypertension, Diabetes, and Acute Illnesses',
        'icon' => 'fa-user-md',
        'badge' => 'General Care',
        'color' => 'blue',
        'active_cohort' => 'Primary care outpatient visits',
        'm1' => $genForecastM1,
        'm2' => $genForecastM2,
        'm3' => $genForecastM3,
        'm1_label' => $forecastMonthLabels[0],
        'm2_label' => $forecastMonthLabels[1],
        'm3_label' => $forecastMonthLabels[2],
        'total_3m' => $genForecastM1 + $genForecastM2 + $genForecastM3,
        'trend_pct' => 12,
        'trend_label' => '+12% projected demand for maintenance & acute care',
        'insight' => 'Expect higher outpatient consultations for seasonal cough, colds, and maintenance refill visits (Amlodipine, Losartan, Metformin). Ensure ample buffer inventory.',
    ];
} catch (Throwable $e) {
    $categoryForecast = [];
}

// Seasonal disease & trends
$seasonalDiseaseRows = [];
$seasonalTopMonths = [];
$seasonalDatasets = [];
$allDiseaseSet = [];
$totalConditionCases = 0;
$diseaseTrendMonths = [];
$diseaseTrendLabels = [];
$diseaseTrendSeries = [];
$diseaseTrendColors = [];
$topDiseaseNames = [];
$diseaseTrendError = null;
$trendToday = new DateTimeImmutable('today');
$trendStart = $trendToday->modify('first day of this month')->modify('-11 months');
$trendEndExclusive = $trendToday->modify('+1 day');
$diseaseTrendPeriodLabel = $trendStart->format('M Y') . ' – ' . $trendToday->format('M Y');

for ($month = $trendStart; $month <= $trendToday->modify('first day of this month'); $month = $month->modify('+1 month')) {
    $diseaseTrendMonths[] = $month->format('Y-m');
    $diseaseTrendLabels[] = $month->format('M Y');
}

try {
    $diagnosisStmt = $pdo->prepare(
        'SELECT diagnosis_sources.ym,
                diagnosis_sources.condition_name,
                COUNT(DISTINCT diagnosis_sources.patient_id) AS patient_count
         FROM (
             SELECT DATE_FORMAT(diagnosed_on, \'%Y-%m\') AS ym,
                    patient_id,
                    CASE LOWER(TRIM(condition_name))
                        WHEN \'hypertension\' THEN \'Hypertension\'
                        WHEN \'diabetes\' THEN \'Diabetes Type 2\'
                        WHEN \'diabetes type 2\' THEN \'Diabetes Type 2\'
                        WHEN \'type 2 diabetes mellitus\' THEN \'Diabetes Type 2\'
                        ELSE TRIM(condition_name)
                    END AS condition_name
             FROM patient_conditions
             WHERE diagnosed_on >= ? AND diagnosed_on < ?
             UNION ALL
             SELECT DATE_FORMAT(date_diagnosed, \'%Y-%m\') AS ym,
                    patient_id,
                    CASE diagnosis_type
                        WHEN \'hypertension\' THEN \'Hypertension\'
                        WHEN \'diabetes\' THEN \'Diabetes Type 2\'
                        WHEN \'cardiovascular\' THEN \'Cardiovascular Disease\'
                        WHEN \'asthma_copd\' THEN \'Asthma/COPD\'
                        WHEN \'chronic_kidney\' THEN \'Chronic Kidney Disease\'
                        WHEN \'cancer\' THEN \'Cancer\'
                        ELSE \'Other Chronic Condition\'
                    END AS condition_name
             FROM ncd_records
             WHERE diagnosis_type <> \'hypertension_diabetes\'
               AND date_diagnosed >= ? AND date_diagnosed < ?
             UNION ALL
             SELECT DATE_FORMAT(date_diagnosed, \'%Y-%m\') AS ym,
                    patient_id,
                    \'Hypertension\' AS condition_name
             FROM ncd_records
             WHERE diagnosis_type = \'hypertension_diabetes\'
               AND date_diagnosed >= ? AND date_diagnosed < ?
             UNION ALL
             SELECT DATE_FORMAT(date_diagnosed, \'%Y-%m\') AS ym,
                    patient_id,
                    \'Diabetes Type 2\' AS condition_name
             FROM ncd_records
             WHERE diagnosis_type = \'hypertension_diabetes\'
               AND date_diagnosed >= ? AND date_diagnosed < ?
         ) AS diagnosis_sources
         GROUP BY diagnosis_sources.ym, diagnosis_sources.condition_name
         ORDER BY diagnosis_sources.ym ASC, diagnosis_sources.condition_name ASC'
    );
    $trendStartDate = $trendStart->format('Y-m-d');
    $trendEndDate = $trendEndExclusive->format('Y-m-d');
    $diagnosisStmt->execute([
        $trendStartDate,
        $trendEndDate,
        $trendStartDate,
        $trendEndDate,
        $trendStartDate,
        $trendEndDate,
        $trendStartDate,
        $trendEndDate,
    ]);
    $diagnosisRows = $diagnosisStmt->fetchAll(PDO::FETCH_ASSOC);

    $monthlyCounts = [];
    $conditionTotals = [];
    foreach ($diagnosisRows as $row) {
        $name = $row['condition_name'];
        $count = (int)$row['patient_count'];
        $monthlyCounts[$row['ym']][$name] = $count;
        $conditionTotals[$name] = ($conditionTotals[$name] ?? 0) + $count;
    }

    arsort($conditionTotals);
    $topDiseaseNames = array_slice(array_keys($conditionTotals), 0, 5);
    $allDiseaseSet = array_intersect_key($conditionTotals, array_flip($topDiseaseNames));
    $totalConditionCases = array_sum($allDiseaseSet);

    $knownDiseaseColors = [
        'Arthritis' => '#0ea5a4',
        'Hypertension' => '#2563eb',
        'Migraine' => '#f59e0b',
        'Diabetes Type 2' => '#8b5cf6',
        'Allergic Rhinitis' => '#10b981',
        'Asthma' => '#ec4899',
        'Hypothyroidism' => '#6366f1',
        'Asthma/COPD' => '#ec4899',
        'Cardiovascular Disease' => '#f97316',
        'Chronic Kidney Disease' => '#14b8a6',
        'Cancer' => '#64748b',
    ];
    $fallbackPalette = ['#0284c7', '#d97706', '#059669', '#7c3aed', '#db2777'];
    foreach ($topDiseaseNames as $index => $name) {
        $diseaseTrendColors[$name] = $knownDiseaseColors[$name] ?? $fallbackPalette[$index % count($fallbackPalette)];
        $diseaseTrendSeries[$name] = [];
        foreach ($diseaseTrendMonths as $yearMonth) {
            $diseaseTrendSeries[$name][] = $monthlyCounts[$yearMonth][$name] ?? 0;
        }
    }

    foreach ($diseaseTrendMonths as $index => $yearMonth) {
        $diseasesInMonth = [];
        foreach ($topDiseaseNames as $name) {
            $count = $diseaseTrendSeries[$name][$index] ?? 0;
            if ($count > 0) {
                $diseasesInMonth[$name] = $count;
            }
        }
        $totalMonthPatients = array_sum($diseasesInMonth);
        $diseaseParts = [];
        foreach ($diseasesInMonth as $name => $count) {
            $diseaseParts[] = "$name ($count)";
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m', $yearMonth);
        $seasonalDiseaseRows[] = [
            'month_no' => (int)$date->format('n'),
            'month_label' => $diseaseTrendLabels[$index],
            'total_cases' => $totalMonthPatients,
            'diseases' => $diseasesInMonth,
            'disease_summary' => $diseaseParts ? implode(', ', $diseaseParts) : 'No diagnoses recorded'
        ];
    }

    $sortedSeason = $seasonalDiseaseRows;
    usort($sortedSeason, fn($a, $b) => (int)$b['total_cases'] <=> (int)$a['total_cases']);
    $seasonalTopMonths = array_filter(array_slice($sortedSeason, 0, 3), fn($row) => $row['total_cases'] > 0);

    foreach ($topDiseaseNames as $name) {
        $seasonalDatasets[] = [
            'label' => $name,
            'data' => $diseaseTrendSeries[$name],
            'backgroundColor' => $diseaseTrendColors[$name],
            'borderColor' => $diseaseTrendColors[$name],
            'borderWidth' => 1,
            'borderRadius' => 3,
        ];
    }
} catch (Throwable $e) {
    error_log('Disease trend query failed: ' . $e->getMessage());
    $diseaseTrendError = 'Disease trends could not be loaded. Please try again later.';
}

if ($summary) {
    $firstWeek = array_slice($forecastRows, 0, min(7, count($forecastRows)));
    $laterPeriod = count($forecastRows) > 7 ? array_slice($forecastRows, 7) : [];
    $firstWeekAverage = count($firstWeek) ? array_sum(array_column($firstWeek, 'value')) / count($firstWeek) : 0;
    $laterAverage = count($laterPeriod) ? array_sum(array_column($laterPeriod, 'value')) / count($laterPeriod) : $summary['forecast_average'];
    $changeVsRecent = $summary['forecast_average'] - $summary['recent_average'];
    $changeWord = abs($changeVsRecent) < 0.5 ? 'about the same as' : ($changeVsRecent > 0 ? 'higher than' : 'lower than');

    $planningNotes = [
        'Plan for around ' . number_format($summary['forecast_average'], 1) . ' ' . $unitLabel . ' per day.',
        'That is ' . $changeWord . ' the recent average of ' . number_format($summary['recent_average'], 1) . '.',
        'The highest single-day estimate is ' . number_format($summary['peak_value'], 1) . ' on ' . $summary['peak_date'] . '.',
    ];
}
?>

<?php display_flash_messages(); ?>
<?php if (!empty($error)): ?>
  <div class="mb-6 bg-rose-50 border-l-4 border-rose-500 p-4 rounded-r-xl shadow-xs">
    <div class="flex items-start gap-3">
      <i class="fas fa-exclamation-circle text-rose-500 text-lg mt-0.5"></i>
      <div>
        <h4 class="text-sm font-bold text-rose-800">Forecasting Model Error</h4>
        <p class="text-xs text-rose-700 mt-1"><?= h($error) ?></p>
      </div>
    </div>
  </div>
<?php endif; ?>
<div class="mb-6 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 text-sm text-amber-900">
  <strong>Forecasts are experimental.</strong> Do not use projections or suggested orders for operational decisions until they have been validated against complete, representative historical data. Synthetic demo data is isolated from operational records.
</div>

<!-- Printable Official Header (Visible only when full-page printing) -->
<div class="hidden print:flex mb-6 border-b-2 border-slate-800 pb-4 items-center justify-between gap-4">
  <div class="shrink-0 flex items-center gap-3">
    <img src="/HealthLogs/public/assets/images/logo.jpeg" alt="HealthLogs Logo" class="w-14 h-14 rounded-xl object-cover border border-slate-300 shadow-2xs">
    <div>
      <div class="text-[11px] uppercase tracking-widest text-slate-600 font-bold">Republic of the Philippines &bull; Department of Health</div>
      <div class="text-base font-bold text-slate-900">Barangay Health Center &amp; Care Hub &bull; HealthLogs</div>
      <div class="text-xs font-semibold text-teal-800">Predictive Analytics &amp; 3-Month Demand Forecasting Report</div>
    </div>
  </div>
  <div class="shrink-0 text-right text-xs text-slate-500">
    <div><strong>Date:</strong> <?= date('M d, Y') ?></div>
    <div><strong>Time:</strong> <?= date('h:i A') ?></div>
  </div>
</div>

<!-- Page Banner -->
<div class="bg-white p-4 sm:p-6 rounded-xl shadow print:hidden">
  <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
    <div>
      <div class="text-xs font-bold uppercase tracking-wider text-teal-700">Predictive Health Analytics</div>
      <div class="text-2xl font-bold text-slate-900 mt-1">3-Month Demand &amp; Patient Visit Forecasting</div>
      <p class="text-sm text-slate-500 mt-1">Forecasts specific medicine consumption needs and projected patient visits by program (Maternal, Immunization, TB, General Care) based on historical health data.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <span class="app-chip bg-teal-50 text-teal-700 border border-teal-200">
        <i class="fas fa-chart-line mr-1 text-xs"></i> 3-Month Projection
      </span>
      <button type="button" onclick="window.print()" class="inline-flex items-center justify-center bg-slate-900 hover:bg-slate-800 text-white px-4 py-2.5 rounded-lg text-sm font-semibold shadow transition">
        <i class="fas fa-print mr-1.5 text-xs"></i> Print Forecast Report
      </button>
    </div>
  </div>
</div>

<!-- ============================================================ -->
<!-- SECTION 1: 3-MONTH MEDICINE DEMAND & INVENTORY REORDER FORECAST -->
<!-- ============================================================ -->
<div class="mt-6 bg-white p-5 sm:p-6 rounded-2xl shadow-sm border border-slate-200/90 border-t-4 border-t-teal-600">
  <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 border-b border-slate-100 pb-4">
    <div>
      <div class="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-teal-800 bg-teal-50 px-3 py-1 rounded-full border border-teal-200">
        <i class="fas fa-pills text-teal-600"></i>
        <span>Medicine Demand Forecasting (Next 3 Months)</span>
      </div>
      <h3 class="text-xl font-bold text-slate-900 mt-2">Which Medicines Will Be In High Demand?</h3>
      <p class="text-xs text-slate-500 mt-0.5">Projects 3-month unit consumption per medicine based on historical dispensing velocity, daily burn rate, 90-day FEFO expiry risk, and +20% safety buffer.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <div class="text-xs text-teal-900 bg-teal-50/70 px-3 py-2 rounded-xl border border-teal-200/80 font-medium">
        <i class="fas fa-shield-heart text-teal-600 mr-1"></i>
        <strong>+20% Buffer</strong> &amp; <strong>90d FEFO</strong> Check
      </div>
      <button type="button" id="exportMedReorderCsvBtn" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 text-xs font-semibold shadow-2xs transition cursor-pointer" title="Download CSV of medicines needing reorder">
        <i class="fas fa-file-csv text-teal-600"></i>
        <span>Export Reorder CSV</span>
      </button>
      <button type="button" id="printMedReorderRisBtn" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold shadow-2xs transition cursor-pointer" title="Print official Requisition & Issue Slip (RIS) for procurement">
        <i class="fas fa-print text-amber-400"></i>
        <span>Print Requisition Slip (RIS)</span>
      </button>
    </div>
  </div>

  <!-- Medicine Summary Cards -->
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-5">
    <div class="rounded-xl border border-rose-200 border-l-4 border-l-rose-500 bg-gradient-to-br from-rose-50/80 via-white to-rose-50/30 p-4 shadow-2xs">
      <div class="text-xs uppercase tracking-wider font-bold text-rose-700 flex items-center justify-between">
        <span>Critical Stockout Risk</span>
        <span class="w-7 h-7 rounded-lg bg-rose-100 text-rose-600 inline-flex items-center justify-center"><i class="fas fa-exclamation-triangle"></i></span>
      </div>
      <div class="text-3xl font-extrabold text-rose-950 mt-2"><?= $medicineSummaryStats['critical_count'] ?></div>
      <div class="text-xs text-rose-700 font-medium mt-1">Stock runs out in &lt; 30 days</div>
    </div>

    <div class="rounded-xl border border-amber-200 border-l-4 border-l-amber-500 bg-gradient-to-br from-amber-50/80 via-white to-amber-50/30 p-4 shadow-2xs">
      <div class="text-xs uppercase tracking-wider font-bold text-amber-800 flex items-center justify-between">
        <span>Reorder Recommended</span>
        <span class="w-7 h-7 rounded-lg bg-amber-100 text-amber-600 inline-flex items-center justify-center"><i class="fas fa-cart-arrow-down"></i></span>
      </div>
      <div class="text-3xl font-extrabold text-amber-950 mt-2"><?= $medicineSummaryStats['reorder_count'] ?></div>
      <div class="text-xs text-amber-800 font-medium mt-1">
        Stock below 3M demand<?php if ($medicineSummaryStats['near_expiry_meds'] > 0): ?> &bull; <?= $medicineSummaryStats['near_expiry_meds'] ?> near-expiry<?php endif; ?>
      </div>
    </div>

    <div class="rounded-xl border border-emerald-200 border-l-4 border-l-emerald-500 bg-gradient-to-br from-emerald-50/80 via-white to-emerald-50/30 p-4 shadow-2xs">
      <div class="text-xs uppercase tracking-wider font-bold text-emerald-800 flex items-center justify-between">
        <span>Adequate Stock</span>
        <span class="w-7 h-7 rounded-lg bg-emerald-100 text-emerald-600 inline-flex items-center justify-center"><i class="fas fa-check-circle"></i></span>
      </div>
      <div class="text-3xl font-extrabold text-emerald-950 mt-2"><?= $medicineSummaryStats['adequate_count'] ?></div>
      <div class="text-xs text-emerald-700 font-medium mt-1">Stock covers 3+ months demand</div>
    </div>

    <div class="rounded-xl border border-indigo-200 border-l-4 border-l-indigo-500 bg-gradient-to-br from-indigo-50/80 via-white to-indigo-50/30 p-4 shadow-2xs">
      <div class="text-xs uppercase tracking-wider font-bold text-indigo-800 flex items-center justify-between">
        <span>3-Month Projected Dispense</span>
        <span class="w-7 h-7 rounded-lg bg-indigo-100 text-indigo-600 inline-flex items-center justify-center"><i class="fas fa-boxes-stacked"></i></span>
      </div>
      <div class="text-3xl font-extrabold text-indigo-950 mt-2 font-mono"><?= number_format($medicineSummaryStats['total_demand_3m']) ?></div>
      <div class="text-xs text-indigo-700 font-medium mt-1">Total projected units needed</div>
    </div>
  </div>

  <!-- Multi-Month Chart: Top In-Demand Medicines -->
  <div class="mt-6 bg-gradient-to-b from-slate-50/90 to-white p-4 sm:p-5 rounded-xl border border-slate-200 shadow-2xs">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div class="flex items-center gap-2">
        <span class="w-2.5 h-2.5 rounded-full bg-teal-600"></span>
        <div class="text-xs font-bold uppercase tracking-wider text-slate-800">Top Medicines Projected Demand by Month (<?= h(implode(' · ', $forecastMonthLabels)) ?>)</div>
      </div>
      <div class="flex flex-wrap items-center gap-3 text-[11px] font-medium text-slate-600">
        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-teal-600 inline-block"></span> <?= h($forecastMonthLabels[0]) ?> (+30d)</span>
        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-indigo-600 inline-block"></span> <?= h($forecastMonthLabels[1]) ?> (+60d)</span>
        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-purple-600 inline-block"></span> <?= h($forecastMonthLabels[2]) ?> (+90d)</span>
        <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-amber-500 inline-block"></span> Current Stock</span>
      </div>
    </div>
    <div class="h-64 sm:h-72">
      <canvas id="medicineForecastBarChart"></canvas>
    </div>
  </div>

  <!-- Detailed Medicine Demand & Stock Reorder Table -->
  <div class="mt-6">
    <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-3 mb-3">
      <div>
        <div class="text-sm font-bold text-slate-900">Medicine Demand Breakdown &amp; Suggested Reorder Quantities</div>
        <div class="text-[11px] text-slate-500">Includes daily burn-rate stockout countdown, clinical program driver tags, and 90-day FEFO batch expiry checks.</div>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <div class="relative">
          <i class="fas fa-search text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 text-[11px]"></i>
          <input type="text" id="medForecastSearchInput" placeholder="Search medicine or generic..." class="pl-7 pr-3 py-1.5 rounded-lg border border-slate-200 text-xs bg-white focus:outline-none focus:ring-2 focus:ring-teal-500 w-48 sm:w-56" />
        </div>
        <select id="medProgramFilterSelect" class="px-2.5 py-1.5 rounded-lg border border-slate-200 text-xs bg-white text-slate-700 font-medium focus:outline-none focus:ring-2 focus:ring-teal-500">
          <option value="all">All Clinical Programs</option>
          <option value="Maternal & Prenatal">Maternal &amp; Prenatal</option>
          <option value="NCD Maintenance">NCD Maintenance</option>
          <option value="Anti-Infective">Anti-Infective</option>
          <option value="Pediatric & Acute">Pediatric &amp; Acute</option>
          <option value="General Care">General Care</option>
        </select>
        <div class="flex flex-wrap items-center gap-1">
          <button type="button" class="med-filter-btn px-2.5 py-1.5 rounded-lg bg-slate-900 text-white font-semibold transition cursor-pointer" data-med-filter="all">All (<?= count($medicineForecastList) ?>)</button>
          <button type="button" class="med-filter-btn px-2.5 py-1.5 rounded-lg bg-slate-100 text-slate-700 hover:bg-rose-50 hover:text-rose-800 transition cursor-pointer" data-med-filter="Critical Shortage">Critical (<?= $medicineSummaryStats['critical_count'] ?>)</button>
          <button type="button" class="med-filter-btn px-2.5 py-1.5 rounded-lg bg-slate-100 text-slate-700 hover:bg-amber-50 hover:text-amber-800 transition cursor-pointer" data-med-filter="Reorder Needed">Reorder (<?= $medicineSummaryStats['reorder_count'] ?>)</button>
          <button type="button" class="med-filter-btn px-2.5 py-1.5 rounded-lg bg-slate-100 text-slate-700 hover:bg-emerald-50 hover:text-emerald-800 transition cursor-pointer" data-med-filter="Adequate Stock">Adequate (<?= $medicineSummaryStats['adequate_count'] ?>)</button>
        </div>
      </div>
    </div>

    <div class="overflow-x-auto -mx-4 sm:mx-0 px-4 sm:px-0 rounded-xl border border-slate-200">
      <table class="w-full text-left text-xs min-w-[820px] border-collapse" id="medicineForecastTable">
        <thead>
          <tr class="border-b border-slate-200 bg-slate-100/90 text-slate-700 uppercase font-bold">
            <th class="py-3 px-3">Medicine &amp; Program</th>
            <th class="py-3 px-3 text-right">Current Stock &amp; Supply</th>
            <th class="py-3 px-3 text-right bg-teal-50/70 text-teal-900"><?= h($forecastMonthLabels[0]) ?> (+30d)</th>
            <th class="py-3 px-3 text-right bg-indigo-50/70 text-indigo-900"><?= h($forecastMonthLabels[1]) ?> (+60d)</th>
            <th class="py-3 px-3 text-right bg-purple-50/70 text-purple-900"><?= h($forecastMonthLabels[2]) ?> (+90d)</th>
            <th class="py-3 px-3 text-right font-extrabold bg-slate-200/70 text-slate-900">Total 3M Demand</th>
            <th class="py-3 px-3 text-center">Stock Status</th>
            <th class="py-3 px-3 text-right font-bold text-teal-900">Suggested Reorder / Action</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 text-slate-700">
          <?php if (empty($medicineForecastList)): ?>
            <tr>
              <td colspan="8" class="py-6 text-center text-slate-400">No medicine transaction history available for forecasting.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($medicineForecastList as $m): ?>
              <?php
                $rowShade = 'hover:bg-slate-50/90';
                if ($m['status'] === 'Critical Shortage') {
                    $rowShade = 'bg-rose-50/30 hover:bg-rose-50/60';
                } elseif ($m['status'] === 'Reorder Needed' || $m['status'] === 'Low Buffer') {
                    $rowShade = 'bg-amber-50/25 hover:bg-amber-50/50';
                }
                $searchHaystack = strtolower($m['name'] . ' ' . $m['generic_name'] . ' ' . $m['program_tag'] . ' ' . $m['status']);
              ?>
              <tr class="med-row <?= $rowShade ?> transition"
                  data-med-status="<?= h($m['status']) ?>"
                  data-med-program="<?= h($m['program_tag']) ?>"
                  data-med-search="<?= h($searchHaystack) ?>"
                  data-med-name="<?= h($m['name']) ?>"
                  data-med-generic="<?= h($m['generic_name']) ?>"
                  data-med-unit="<?= h($m['unit']) ?>"
                  data-med-stock="<?= (int)$m['current_stock'] ?>"
                  data-med-days="<?= h($m['days_supply_label']) ?>"
                  data-med-nearexp="<?= (int)$m['near_expiry_stock_90d'] ?>"
                  data-med-demand3m="<?= (int)$m['forecast_total_3m'] ?>"
                  data-med-reorder="<?= (int)$m['suggested_order'] ?>">
                <td class="py-2.5 px-3 whitespace-nowrap">
                  <div class="font-bold text-slate-900"><?= h($m['name']) ?></div>
                  <div class="text-[11px] text-slate-500"><?= h($m['generic_name']) ?> &bull; <?= h($m['unit']) ?></div>
                  <div class="mt-1">
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-semibold border <?= $m['program_badge'] ?>">
                      <i class="fas <?= h($m['program_icon']) ?> text-[9px]"></i>
                      <?= h($m['program_tag']) ?>
                    </span>
                  </div>
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-semibold text-slate-800 whitespace-nowrap">
                  <div><?= number_format($m['current_stock']) ?> <?= h($m['unit']) ?></div>
                  <div class="mt-0.5">
                    <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-sans font-semibold border <?= $m['days_supply_badge'] ?>" title="Estimated days of stock remaining based on projected daily burn rate">
                      <i class="fas fa-hourglass-half text-[9px]"></i>
                      <?= h($m['days_supply_label']) ?>
                    </span>
                  </div>
                  <?php if (!empty($m['near_expiry_stock_90d']) && $m['near_expiry_stock_90d'] > 0): ?>
                    <div class="text-[10px] text-amber-700 font-sans font-semibold mt-0.5" title="Batch stock expiring within the 90-day forecast window<?= $m['earliest_near_expiry'] ? ' (earliest: ' . h($m['earliest_near_expiry']) . ')' : '' ?>">
                      <i class="fas fa-clock text-[9px] mr-0.5"></i> <?= number_format($m['near_expiry_stock_90d']) ?> exp. within 90d
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($m['expired_stock']) && $m['expired_stock'] > 0): ?>
                    <div class="text-[10px] text-rose-600 font-sans font-semibold mt-0.5" title="Excluded from available inventory and forecasting computation due to expiration">
                      <i class="fas fa-ban text-[9px] mr-0.5"></i> <?= number_format($m['expired_stock']) ?> exp. excluded
                    </div>
                  <?php endif; ?>
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-semibold text-teal-900 bg-teal-50/25 whitespace-nowrap">
                  <?= number_format($m['forecast_m1']) ?>
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-semibold text-indigo-900 bg-indigo-50/25 whitespace-nowrap">
                  <?= number_format($m['forecast_m2']) ?>
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-semibold text-purple-900 bg-purple-50/25 whitespace-nowrap">
                  <?= number_format($m['forecast_m3']) ?>
                </td>
                <td class="py-2.5 px-3 text-right font-mono font-extrabold text-slate-900 bg-slate-100/60 whitespace-nowrap">
                  <?= number_format($m['forecast_total_3m']) ?>
                </td>
                <td class="py-2.5 px-3 text-center whitespace-nowrap">
                  <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold border <?= $m['status_badge'] ?>">
                    <?= h($m['status']) ?>
                  </span>
                </td>
                <td class="py-2.5 px-3 text-right whitespace-nowrap">
                  <?php if ($m['suggested_order'] > 0): ?>
                    <div class="flex flex-col items-end gap-1">
                      <span class="font-mono font-bold text-rose-800 bg-rose-100/80 px-2.5 py-0.5 rounded-md border border-rose-300">
                        +<?= number_format($m['suggested_order']) ?> <?= h($m['unit']) ?>
                      </span>
                      <?php if (function_exists('can_manage_clinical_records') && can_manage_clinical_records()): ?>
                        <a href="/HealthLogs/public/inventory/transactions/form.php?medicine_id=<?= (int)$m['id'] ?>&amp;quantity=<?= (int)$m['suggested_order'] ?>"
                           class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-teal-600 hover:bg-teal-700 text-white text-[10px] font-semibold shadow-2xs transition"
                           title="Pre-fill stock-in transaction for <?= h($m['name']) ?> (+<?= (int)$m['suggested_order'] ?> <?= h($m['unit']) ?>)">
                          <i class="fas fa-plus-circle text-[9px]"></i>
                          <span>Restock</span>
                        </a>
                      <?php endif; ?>
                    </div>
                  <?php else: ?>
                    <span class="inline-flex items-center gap-1 text-emerald-700 font-semibold bg-emerald-50 px-2 py-0.5 rounded-md border border-emerald-200">&check; Sufficient</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <div id="medicineForecastPagination" class="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 px-3 py-3 border-t border-slate-200"></div>
  </div>
</div>

<!-- ============================================================ -->
<!-- SECTION 2: 3-MONTH PATIENT VISITS & HEALTH PROGRAM FORECASTING -->
<!-- ============================================================ -->
<div class="mt-8 bg-white p-5 sm:p-6 rounded-xl shadow border border-slate-100">
  <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 border-b pb-4">
    <div>
      <div class="inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-wider text-rose-700 bg-rose-50 px-2.5 py-1 rounded-full border border-rose-200">
        <i class="fas fa-users"></i>
        <span>Program &amp; Category Patient Visit Forecasting (Next 1–3 Months)</span>
      </div>
      <h3 class="text-xl font-bold text-slate-900 mt-2">Which Patient Groups Will Visit Most in Next 3 Months?</h3>
      <p class="text-xs text-slate-500 mt-0.5">Forecasts specific patient demographics (Buntis/Pregnant Women, Child Immunization, Family Planning Clients, General Care) to allocate clinical staff and resources proactively.</p>
    </div>
  </div>

  <!-- 4 Program Forecasting Cards -->
  <div class="grid grid-cols-1 md:grid-cols-2 gap-5 mt-6">
    <?php foreach ($categoryForecast as $catKey => $cat): ?>
      <div class="rounded-xl border border-slate-200 bg-slate-50/50 p-5 hover:border-slate-300 transition-all flex flex-col justify-between">
        <div>
          <div class="flex items-center justify-between">
            <div class="flex items-center gap-2.5">
              <span class="w-10 h-10 rounded-xl bg-<?= $cat['color'] ?>-100 text-<?= $cat['color'] ?>-700 flex items-center justify-center font-bold text-base shadow-2xs">
                <i class="fas <?= $cat['icon'] ?>"></i>
              </span>
              <div>
                <h4 class="font-bold text-slate-900 text-base"><?= h($cat['title']) ?></h4>
                <div class="text-xs text-slate-400"><?= h($cat['subtitle']) ?></div>
              </div>
            </div>
            <span class="text-[11px] font-bold px-2.5 py-1 rounded-full bg-<?= $cat['color'] ?>-50 text-<?= $cat['color'] ?>-800 border border-<?= $cat['color'] ?>-200">
              <?= h($cat['badge']) ?>
            </span>
          </div>

          <!-- Monthly Progression -->
          <div class="grid grid-cols-3 gap-2 mt-4 bg-white p-3 rounded-lg border border-slate-200 text-center">
            <div>
              <div class="text-[10px] uppercase font-bold text-slate-400"><?= h($cat['m1_label'] ?? $forecastMonthLabels[0]) ?></div>
              <div class="text-xl font-extrabold text-slate-800 mt-1"><?= number_format($cat['m1']) ?></div>
              <div class="text-[10px] text-slate-500">visits</div>
            </div>
            <div class="border-x border-slate-100">
              <div class="text-[10px] uppercase font-bold text-slate-400"><?= h($cat['m2_label'] ?? $forecastMonthLabels[1]) ?></div>
              <div class="text-xl font-extrabold text-teal-700 mt-1"><?= number_format($cat['m2']) ?></div>
              <div class="text-[10px] text-slate-500">visits</div>
            </div>
            <div>
              <div class="text-[10px] uppercase font-bold text-slate-400"><?= h($cat['m3_label'] ?? $forecastMonthLabels[2]) ?></div>
              <div class="text-xl font-extrabold text-blue-700 mt-1"><?= number_format($cat['m3']) ?></div>
              <div class="text-[10px] text-slate-500">visits</div>
            </div>
          </div>

          <!-- Trend Banner -->
          <div class="mt-3 text-xs font-semibold text-<?= $cat['color'] ?>-800 flex items-center gap-1.5">
            <i class="fas fa-arrow-trend-up"></i>
            <span><?= h($cat['trend_label']) ?></span>
          </div>

          <!-- Clinical Insight -->
          <p class="text-xs text-slate-600 mt-2 bg-white p-3 rounded-lg border border-slate-150 leading-relaxed">
            <strong>Key Insight:</strong> <?= h($cat['insight']) ?>
          </p>
        </div>

        <div class="mt-4 pt-3 border-t border-slate-200/80 flex items-center justify-between text-xs text-slate-500">
          <span>Cohort Basis: <strong><?= h($cat['active_cohort']) ?></strong></span>
          <span class="font-bold text-slate-900">3M Total: <?= number_format($cat['total_3m']) ?> visits</span>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- Category Comparison Chart -->
  <div class="mt-6 bg-slate-50/60 p-4 rounded-xl border border-slate-200">
    <div class="flex items-center justify-between mb-2">
      <div class="text-xs font-bold uppercase tracking-wider text-slate-700">Health Program Visit Comparison (<?= h(implode(' · ', $forecastMonthLabels)) ?>)</div>
      <span class="text-[11px] text-slate-400">Unit: Expected Consultations / Visits</span>
    </div>
    <div class="h-64 sm:h-72">
      <canvas id="categoryForecastBarChart"></canvas>
    </div>
  </div>
</div>

<!-- ============================================================ -->
<!-- SECTION 3: DAILY TIME-SERIES FORECAST & ARIMA MODEL RUNNER   -->
<!-- ============================================================ -->
<div class="mt-8 bg-white p-6 rounded-xl shadow border border-slate-100">
  <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between border-b pb-4">
    <div>
      <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Statistical Analysis</div>
      <div class="text-xl font-bold text-slate-900 mt-1">Daily Time-Series ARIMA Model Generator</div>
      <p class="text-xs text-slate-500 mt-0.5">Runs auto-ARIMA machine learning algorithms across daily historical telemetry.</p>
    </div>
    <div class="text-xs text-slate-500">
      Select series and horizon to generate mathematical confidence intervals.
    </div>
  </div>

  <form id="arimaForecastForm" class="mt-5 grid grid-cols-1 md:grid-cols-3 gap-4" method="post">
    <div>
      <label class="block text-xs font-semibold text-slate-700 uppercase tracking-wider">What to forecast</label>
      <select name="series_key" class="mt-1 w-full border rounded-lg px-3 py-2 text-sm bg-white focus:ring-2 focus:ring-teal-500">
        <?php foreach ($seriesOptions as $key => $label): ?>
          <option value="<?= h($key) ?>" <?= $seriesKey === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-slate-700 uppercase tracking-wider">Days to look ahead (Horizon)</label>
      <input name="horizon" value="<?= h($horizon) ?>" type="number" min="1" max="90" class="mt-1 w-full border rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-teal-500" />
    </div>
    <div>
      <label class="block text-xs font-semibold text-slate-700 uppercase tracking-wider">Data source</label>
      <select name="data_source" class="mt-1 w-full border rounded-lg px-3 py-2 text-sm bg-white focus:ring-2 focus:ring-teal-500">
        <option value="operational" <?= $dataSource === 'operational' ? 'selected' : '' ?>>Operational tables (may include test data)</option>
        <option value="demo" <?= $dataSource === 'demo' ? 'selected' : '' ?>>Synthetic demo data</option>
      </select>
    </div>
    <div class="md:col-span-3">
      <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-3">
        Forecasts are experimental until validated with representative, complete historical records. Demo data is stored separately and must not be used for operational decisions.
      </p>
      <button class="bg-slate-900 hover:bg-slate-800 text-white px-5 py-2.5 rounded-lg text-sm font-semibold shadow transition" type="submit">
        <i class="fas fa-calculator mr-1.5 text-xs"></i> Run ARIMA Model
      </button>
    </div>
  </form>
</div>

<div class="mt-6 bg-white p-5 rounded-xl shadow border border-slate-100">
  <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
    <div>
      <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Daily Forecast Snapshot</div>
      <div class="text-lg font-bold text-slate-900 mt-1">Fast Mathematical Snapshot</div>
      <p class="text-xs text-slate-500 mt-0.5" id="snapshotIntro">Loading quick forecast snapshot...</p>
    </div>
    <div class="text-xs text-slate-500" id="snapshotMeta">Using selected series settings.</div>
  </div>

  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mt-5">
    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div class="text-xs uppercase tracking-widest text-slate-400">Average / Day</div>
      <div class="text-2xl font-bold mt-2" id="snapshotAverage">--</div>
      <div class="text-xs text-slate-500 mt-1" id="snapshotUnit">--</div>
    </div>
    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div class="text-xs uppercase tracking-widest text-slate-400">Peak Day</div>
      <div class="text-2xl font-bold mt-2" id="snapshotPeak">--</div>
      <div class="text-xs text-slate-500 mt-1" id="snapshotPeakDate">--</div>
    </div>
    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div class="text-xs uppercase tracking-widest text-slate-400">Expected Total</div>
      <div class="text-2xl font-bold mt-2" id="snapshotTotal">--</div>
      <div class="text-xs text-slate-500 mt-1" id="snapshotHorizon">--</div>
    </div>
  </div>

  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mt-6">
    <div class="xl:col-span-2">
      <div class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-3">Daily Projection Preview</div>
      <div id="snapshotDays" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3"></div>
    </div>
    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Model Insights</div>
      <ul class="mt-3 space-y-2.5 text-xs text-slate-700" id="snapshotSummary">
        <li>Loading summary...</li>
      </ul>
    </div>
  </div>
</div>

<div id="arimaResultsPlacement"></div>

<div class="mt-6 grid grid-cols-1 xl:grid-cols-3 gap-6">
  <div class="xl:col-span-2 bg-white p-6 rounded-xl shadow border border-slate-100 flex flex-col justify-between">
    <div>
      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
        <div>
          <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Recorded Diagnoses</div>
          <div class="text-lg font-bold text-slate-900 mt-1">Recorded Diagnoses by Month</div>
          <p class="text-xs text-slate-500 mt-0.5">Rolling 12 months (<?= h($diseaseTrendPeriodLabel) ?>); combines patient conditions and NCD registry diagnoses, counting each patient once per condition and month. Combined hypertension/diabetes NCD entries count under both conditions. Stacked total: <?= (int)$totalConditionCases ?> patient-condition entries across the top <?= count($topDiseaseNames) ?> conditions.</p>
        </div>
        <div class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-teal-50 border border-teal-200 text-teal-800 text-xs font-semibold self-start sm:self-auto">
          <i class="fas fa-layer-group text-[11px] text-teal-600"></i> Stacked by Disease
        </div>
      </div>
      <div class="mt-4 relative min-h-[240px]">
        <?php if (!empty($diseaseTrendError)): ?>
          <p class="text-sm text-rose-700"><?= h($diseaseTrendError) ?></p>
        <?php elseif (empty($topDiseaseNames)): ?>
          <p class="text-sm text-slate-500">No diagnoses were recorded during this 12-month period.</p>
        <?php else: ?>
          <canvas id="seasonalDiseaseChart" height="130"></canvas>
        <?php endif; ?>
      </div>
    </div>

    <!-- Disease Breakdown Pills -->
    <?php if (!empty($allDiseaseSet)): ?>
      <div class="mt-5 pt-3.5 border-t border-slate-100">
        <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-400 mb-2">Top Recorded Conditions in Period (<?= count($allDiseaseSet) ?>):</div>
        <div class="flex flex-wrap gap-1.5">
          <?php 
          $badgePalette = [
            'Arthritis' => ['bg' => 'bg-teal-50', 'text' => 'text-teal-800', 'border' => 'border-teal-200', 'dot' => '#0ea5a4'],
            'Hypertension' => ['bg' => 'bg-blue-50', 'text' => 'text-blue-800', 'border' => 'border-blue-200', 'dot' => '#2563eb'],
            'Migraine' => ['bg' => 'bg-amber-50', 'text' => 'text-amber-800', 'border' => 'border-amber-200', 'dot' => '#f59e0b'],
            'Diabetes Type 2' => ['bg' => 'bg-purple-50', 'text' => 'text-purple-800', 'border' => 'border-purple-200', 'dot' => '#8b5cf6'],
            'Allergic Rhinitis' => ['bg' => 'bg-emerald-50', 'text' => 'text-emerald-800', 'border' => 'border-emerald-200', 'dot' => '#10b981'],
            'Asthma' => ['bg' => 'bg-pink-50', 'text' => 'text-pink-800', 'border' => 'border-pink-200', 'dot' => '#ec4899'],
            'Hypothyroidism' => ['bg' => 'bg-indigo-50', 'text' => 'text-indigo-800', 'border' => 'border-indigo-200', 'dot' => '#6366f1'],
            'Asthma/COPD' => ['bg' => 'bg-pink-50', 'text' => 'text-pink-800', 'border' => 'border-pink-200', 'dot' => '#ec4899'],
            'Cardiovascular Disease' => ['bg' => 'bg-orange-50', 'text' => 'text-orange-800', 'border' => 'border-orange-200', 'dot' => '#f97316'],
            'Chronic Kidney Disease' => ['bg' => 'bg-teal-50', 'text' => 'text-teal-800', 'border' => 'border-teal-200', 'dot' => '#14b8a6'],
            'Cancer' => ['bg' => 'bg-slate-100', 'text' => 'text-slate-800', 'border' => 'border-slate-200', 'dot' => '#64748b'],
          ];
          foreach ($allDiseaseSet as $diseaseName => $count): 
            $style = $badgePalette[$diseaseName] ?? ['bg' => 'bg-slate-50', 'text' => 'text-slate-800', 'border' => 'border-slate-200', 'dot' => '#475569'];
          ?>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium <?= $style['bg'] ?> <?= $style['text'] ?> border <?= $style['border'] ?>">
              <span class="w-2 h-2 rounded-full inline-block" style="background-color: <?= $style['dot'] ?>;"></span>
              <span><?= h($diseaseName) ?></span>
              <span class="font-bold ml-0.5 opacity-80">(<?= (int)$count ?>)</span>
            </span>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div class="bg-white p-6 rounded-xl shadow border border-slate-100 flex flex-col justify-between">
    <div>
      <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Peak Recorded Periods</div>
      <div class="text-lg font-bold text-slate-900 mt-1">Months with Most Recorded Diagnoses</div>
      <p class="text-xs text-slate-500 mt-0.5">Top months in the same rolling 12-month period.</p>

      <div class="mt-4 space-y-3">
        <?php if (!empty($seasonalTopMonths)): ?>
          <?php $rank = 1; foreach ($seasonalTopMonths as $row): ?>
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 transition hover:bg-slate-50">
              <div class="flex items-center justify-between">
                <div class="flex items-center gap-2">
                  <span class="w-5 h-5 rounded-full bg-slate-900 text-white text-[10px] font-bold flex items-center justify-center">#<?= $rank++ ?></span>
                  <span class="font-bold text-slate-900 text-sm"><?= h($row['month_label']) ?></span>
                </div>
                <span class="font-bold text-xs px-2.5 py-0.5 rounded-full bg-teal-100 text-teal-800 border border-teal-200">
                  <?= h((string)$row['total_cases']) ?> patient-condition entries
                </span>
              </div>
              <div class="mt-2.5 text-xs text-slate-600">
                <span class="font-semibold text-slate-700">Distinct patients by condition:</span>
                <div class="mt-1.5 flex flex-wrap gap-1">
                  <?php foreach ($row['diseases'] as $dName => $dCount): ?>
                    <span class="px-2 py-0.5 rounded bg-white border border-slate-200 text-[11px] text-slate-700 font-medium">
                      <?= h($dName) ?>: <strong class="text-slate-900"><?= (int)$dCount ?></strong>
                    </span>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php else: ?>
          <div class="text-xs text-slate-400 py-3">No seasonal disease data yet.</div>
        <?php endif; ?>
      </div>
    </div>

    <div class="mt-4 pt-3 border-t border-slate-100 text-[11px] text-slate-500 leading-relaxed">
      <i class="fas fa-info-circle text-teal-600 mr-1"></i>
      <strong>Data Note:</strong> Both charts above combine patient conditions and NCD registry diagnoses over the same rolling 12-month window. Each condition count is distinct patients for that condition and month; stacked monthly totals can count a patient once per different condition, and combined hypertension/diabetes records count under both. These records do not represent verified prevalence.
    </div>
  </div>
</div>

<div class="mt-6 bg-white p-6 rounded-xl shadow border border-slate-100">
  <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Disease Case Trends</div>
  <div class="text-lg font-bold text-slate-900 mt-1">Top Recorded Diagnoses (<?= h($diseaseTrendPeriodLabel ?? 'Last 12 Months') ?>)</div>
  <p class="text-xs text-slate-500 mt-1">Monthly count of distinct patients with a diagnosis recorded in that month. This reflects recorded diagnoses, not active disease prevalence.</p>
  <?php if (!empty($diseaseTrendError)): ?>
    <p class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800"><?= h($diseaseTrendError) ?></p>
  <?php elseif (empty($topDiseaseNames)): ?>
    <p class="mt-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-600">No diagnoses were recorded during this period.</p>
  <?php endif; ?>
  <canvas id="diseaseTrendChart" height="120" class="mt-4"></canvas>
</div>

<!-- Model Execution Logs History Section -->
<?php
// Query recent runs
$recentRuns = ForecastLogger::getRecentLogs(30);
$successRunsCount = count(array_filter($recentRuns, fn($r) => $r['status'] === 'success'));
$failedRunsCount = count(array_filter($recentRuns, fn($r) => $r['status'] === 'failed'));
?>
<div class="mt-6 bg-white p-4 sm:p-6 rounded-xl shadow">
  <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
    <div>
      <div class="text-sm text-slate-500">Analytics History</div>
      <div class="text-lg font-semibold">Model Execution Logs &amp; ARIMA Parameters</div>
      <p class="text-sm text-slate-500 mt-1">Audit log of fitted models, training points, and statistical parameters.</p>
    </div>
    
    <!-- Filter Toggle: Successful (default) | All Runs | Failed -->
    <div class="flex flex-wrap sm:inline-flex rounded-lg border border-slate-200 bg-slate-100 p-1 text-xs font-medium self-start md:self-auto gap-1 sm:gap-0">
      <button type="button" class="log-filter-btn px-3 py-1.5 rounded-md transition-all bg-white text-slate-900 shadow-xs font-semibold" data-filter="success">
        <i class="fas fa-check-circle text-emerald-600 mr-1"></i> Successful
        <span class="ml-1.5 px-1.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-bold"><?= $successRunsCount ?></span>
      </button>
      <button type="button" class="log-filter-btn px-3 py-1.5 rounded-md transition-all text-slate-600 hover:text-slate-900" data-filter="all">
        All Runs
        <span class="ml-1.5 px-1.5 py-0.5 rounded-full bg-slate-200 text-slate-700 text-[10px] font-bold"><?= count($recentRuns) ?></span>
      </button>
      <?php if ($failedRunsCount > 0): ?>
        <button type="button" class="log-filter-btn px-3 py-1.5 rounded-md transition-all text-slate-600 hover:text-slate-900" data-filter="failed">
          <i class="fas fa-exclamation-triangle text-amber-600 mr-1"></i> Failed
          <span class="ml-1.5 px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold"><?= $failedRunsCount ?></span>
        </button>
      <?php endif; ?>
    </div>
  </div>

  <div class="mt-6 overflow-x-auto -mx-4 sm:mx-0 px-4 sm:px-0">
    <table class="w-full text-left border-collapse text-sm min-w-[760px]">
      <thead>
        <tr class="border-b border-slate-200 text-slate-400 font-medium text-xs">
          <th class="py-3 px-4">Run Time</th>
          <th class="py-3 px-4">Series Key</th>
          <th class="py-3 px-4">Horizon</th>
          <th class="py-3 px-4">Fitted Model</th>
          <th class="py-3 px-4">Training Window</th>
          <th class="py-3 px-3">MAE</th>
          <th class="py-3 px-3">RMSE</th>
          <th class="py-3 px-4">Status</th>
          <th class="py-3 px-4 text-right">Actions</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100 text-slate-700" id="logTableBody">
        <tr id="noFilteredLogsRow" class="hidden">
          <td colspan="9" class="py-8 px-4 text-center text-slate-400">
            <i class="fas fa-filter mr-1.5 text-slate-300"></i> No logs match the selected filter.
          </td>
        </tr>
        <?php if (empty($recentRuns)): ?>
          <tr>
            <td colspan="9" class="py-4 px-4 text-center text-slate-400">No forecasting logs recorded yet.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($recentRuns as $run): 
            $isDemoRun = str_starts_with($run['series_key'], 'demo_');
            $baseSeriesKey = $isDemoRun ? substr($run['series_key'], 5) : $run['series_key'];
            $seriesLabel = ($seriesOptions[$baseSeriesKey] ?? $baseSeriesKey) . ($isDemoRun ? ' (Demo)' : '');
            $statusClass = $run['status'] === 'success' 
              ? 'bg-green-50 text-green-700 border border-green-200' 
              : 'bg-red-50 text-red-700 border border-red-200';
            
            $modelOrderText = 'Auto-fitted ARIMA';
            if ($run['model_type'] === 'ARIMA') {
                $order = $run['model_order'] ?? '';
                $seasonal = $run['seasonal_order'] ?? '';
                if ($order) {
                    $modelOrderText = 'ARIMA' . $order;
                    if ($seasonal && $seasonal !== '(0, 0, 0, 0)' && $seasonal !== '(0, 0, 0, 1)' && $seasonal !== '(0, 0, 0, 7)') {
                        $modelOrderText .= ' x ' . $seasonal;
                    }
                }
            } else {
                $modelOrderText = 'Fast Average';
            }
          ?>
            <tr class="log-row hover:bg-slate-50 transition-colors" data-status="<?= h($run['status']) ?>">
              <td class="py-3 px-4 whitespace-nowrap">
                <?= h(date('M d, Y h:i A', strtotime($run['created_at']))) ?>
              </td>
              <td class="py-3 px-4 font-medium">
                <?= h($seriesLabel) ?>
              </td>
              <td class="py-3 px-4">
                <?= h($run['horizon']) ?> days
              </td>
              <td class="py-3 px-4">
                <span class="px-2.5 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-800 border border-slate-200 font-mono">
                  <?= h($modelOrderText) ?>
                </span>
              </td>
              <td class="py-3 px-4 text-xs text-slate-600">
                <?= !empty($run['training_points']) ? h($run['training_points'] . ' days') : '<span class="text-slate-300">--</span>' ?>
              </td>
              <td class="py-3 px-3 font-mono text-xs text-slate-700">
                <?= $run['mae'] !== null ? h(number_format((float)$run['mae'], 2)) : '<span class="text-slate-300">--</span>' ?>
              </td>
              <td class="py-3 px-3 font-mono text-xs text-slate-700">
                <?= $run['rmse'] !== null ? h(number_format((float)$run['rmse'], 2)) : '<span class="text-slate-300">--</span>' ?>
              </td>
              <td class="py-3 px-4">
                <span class="px-2 py-0.5 rounded text-xs font-medium <?= $statusClass ?>">
                  <?= h(ucfirst($run['status'])) ?>
                </span>
              </td>
              <td class="py-3 px-4 text-right">
                <?php if ($run['status'] === 'success'): ?>
                  <button type="button" 
                          class="view-run-details-btn text-teal-600 hover:text-teal-900 border border-teal-200 hover:bg-teal-50 px-3 py-1 rounded transition-colors text-xs font-medium"
                          data-run-id="<?= (int)$run['id'] ?>">
                    <i class="fas fa-eye mr-1"></i> View Details
                  </button>
                <?php else: ?>
                  <button type="button" 
                          class="view-run-error-btn text-red-600 hover:text-red-900 border border-red-200 hover:bg-red-50 px-3 py-1 rounded transition-colors text-xs font-medium"
                          data-error-msg="<?= h($run['error_message'] ?? 'Unknown script error') ?>">
                    <i class="fas fa-exclamation-triangle mr-1"></i> View Error
                  </button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
  <div id="modelLogsPagination" class="flex flex-col sm:flex-row items-center justify-between gap-3 mt-4 px-3 py-3 border-t border-slate-200"></div>
</div>

<!-- Modal for Model Log Details -->
<div id="modelLogModal" class="fixed inset-0 z-[100] hidden print:hidden" aria-modal="true" role="dialog">
  <!-- Backdrop -->
  <button type="button" class="absolute inset-0 w-full h-full bg-slate-900/50 backdrop-blur-sm border-0 cursor-default" aria-label="Close modal" id="modelLogModalBackdrop"></button>
  
  <div class="flex min-h-screen items-center justify-center p-2 sm:p-4">
    <!-- Modal Card -->
    <div class="relative bg-white rounded-xl shadow-xl border border-slate-200 max-w-4xl w-full max-h-[90vh] flex flex-col overflow-hidden animate-in fade-in zoom-in-95 duration-200">
      
      <!-- Modal Header -->
      <div class="flex items-center justify-between px-4 sm:px-6 py-3 sm:py-4 border-b border-slate-100 bg-slate-50">
        <div>
          <h3 class="text-base sm:text-lg font-semibold text-slate-900" id="modalTitle">Model Details</h3>
          <p class="text-xs text-slate-500 mt-0.5" id="modalSubtitle">Run ID: --</p>
        </div>
        <button type="button" id="modelLogModalClose" class="text-slate-400 hover:text-slate-600 focus:outline-none rounded-lg p-1 hover:bg-slate-100 transition-colors">
          <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>

      <!-- Modal Body (Scrollable) -->
      <div class="p-4 sm:p-6 overflow-y-auto space-y-4 sm:space-y-6 flex-1">
        
        <!-- Run Info Summary Card -->
        <div class="grid grid-cols-2 sm:grid-cols-2 md:grid-cols-4 gap-3 sm:gap-4 p-3 sm:p-4 bg-slate-50 border border-slate-100 rounded-xl">
          <div>
            <div class="text-xs text-slate-400 uppercase tracking-wider">Model Type</div>
            <div class="text-sm font-semibold text-slate-800 mt-1" id="modalModelType">--</div>
          </div>
          <div>
            <div class="text-xs text-slate-400 uppercase tracking-wider">Execution Time</div>
            <div class="text-sm font-semibold text-slate-800 mt-1" id="modalExecTime">--</div>
          </div>
          <div>
            <div class="text-xs text-slate-400 uppercase tracking-wider">History Size</div>
            <div class="text-sm font-semibold text-slate-800 mt-1" id="modalHistorySize">--</div>
          </div>
          <div>
            <div class="text-xs text-slate-400 uppercase tracking-wider">Training Points</div>
            <div class="text-sm font-semibold text-slate-800 mt-1" id="modalTrainingPoints">--</div>
          </div>
        </div>

        <!-- Historical metrics may come from older in-sample runs. -->
        <div class="border border-slate-200 rounded-xl p-5 bg-gradient-to-r from-slate-50 to-teal-50/20">
          <div class="flex items-center justify-between border-b border-slate-200 pb-2 mb-3">
            <h4 class="text-sm font-semibold text-slate-800 flex items-center gap-1.5">
              <i class="fas fa-chart-line text-teal-600"></i> Recorded Error Metrics
            </h4>
            <span id="modalAccuracyRating" class="px-2.5 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-700 border border-slate-200">Historical record</span>
          </div>
          <p class="text-xs text-amber-800 mb-3">Older saved runs may report in-sample metrics and should not be interpreted as measured forecast accuracy.</p>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-3">
            <div class="bg-white p-3.5 rounded-lg border border-slate-200 shadow-2xs">
              <div class="flex items-center justify-between">
                <span class="text-xs uppercase tracking-wider text-slate-500 font-medium">MAE</span>
                <span class="text-[10px] text-slate-400 font-mono">Mean Absolute</span>
              </div>
              <div class="text-xl font-bold text-slate-800 mt-1 font-mono" id="modalMae">--</div>
              <div class="text-xs text-slate-500 mt-1" id="modalMaeDesc">Average deviation per day</div>
            </div>
            <div class="bg-white p-3.5 rounded-lg border border-slate-200 shadow-2xs">
              <div class="flex items-center justify-between">
                <span class="text-xs uppercase tracking-wider text-slate-500 font-medium">MAPE</span>
                <span class="text-[10px] text-slate-400 font-mono">Mean Absolute Percentage</span>
              </div>
              <div class="text-xl font-bold text-slate-800 mt-1 font-mono" id="modalMape">--</div>
              <div class="text-xs text-slate-500 mt-1">Average percentage error</div>
            </div>
            <div class="bg-white p-3.5 rounded-lg border border-slate-200 shadow-2xs">
              <div class="flex items-center justify-between">
                <span class="text-xs uppercase tracking-wider text-slate-500 font-medium">RMSE</span>
                <span class="text-[10px] text-slate-400 font-mono">Root Mean Sq.</span>
              </div>
              <div class="text-xl font-bold text-slate-800 mt-1 font-mono" id="modalRmse">--</div>
              <div class="text-xs text-slate-500 mt-1">Penalizes large outlier spikes</div>
            </div>
          </div>
        </div>

        <!-- Key Takeaways & Planning Insights -->
        <div id="modalSummarySection" class="border border-slate-150 rounded-xl p-5 bg-slate-50/50">
          <h4 class="text-sm font-semibold text-slate-800 border-b border-slate-150 pb-2 mb-3">
            <i class="fas fa-lightbulb mr-1.5 text-amber-500"></i> Key Takeaways & Planning Insights
          </h4>
          <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-3">
            <div class="space-y-3">
              <div class="flex justify-between items-center text-sm">
                <span class="text-slate-500">Expected Daily Average</span>
                <span class="font-bold text-slate-800" id="modalInsightAvg">--</span>
              </div>
              <div class="flex justify-between items-center text-sm border-t border-slate-100 pt-2">
                <span class="text-slate-500">Total Expected Volume</span>
                <span class="font-bold text-slate-800" id="modalInsightTotal">--</span>
              </div>
              <div class="flex justify-between items-center text-sm border-t border-slate-100 pt-2">
                <span class="text-slate-500">Planning Period (Horizon)</span>
                <span class="font-semibold text-slate-800" id="modalInsightHorizon">--</span>
              </div>
            </div>
            <div class="space-y-3">
              <div class="flex justify-between items-center text-sm">
                <span class="text-slate-500">Busiest Expected Day</span>
                <span class="font-bold text-slate-800" id="modalInsightPeak">--</span>
              </div>
              <div class="flex justify-between items-center text-sm border-t border-slate-100 pt-2">
                <span class="text-slate-500">Quietest Expected Day</span>
                <span class="font-bold text-slate-800" id="modalInsightQuiet">--</span>
              </div>
              <div class="flex justify-between items-center text-sm border-t border-slate-100 pt-2">
                <span class="text-slate-500">Usual Daily Range</span>
                <span class="font-semibold text-slate-800" id="modalInsightRange">--</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Forecast Predictions Table -->
        <div>
          <h4 class="text-sm font-semibold text-slate-800 border-b border-slate-100 pb-2 mb-3">
            <i class="fas fa-table mr-1.5 text-blue-500"></i> Forecast Results (Daily Predictions)
          </h4>
          <div class="border border-slate-150 rounded-xl overflow-hidden max-h-[40vh] overflow-y-auto">
            <table class="w-full text-left border-collapse text-xs relative">
              <thead>
                <tr class="bg-slate-50 border-b border-slate-150 text-slate-500 sticky top-0 z-10 shadow-sm">
                  <th class="py-2.5 px-4">Forecast Date</th>
                  <th class="py-2.5 px-4 text-right">Expected Amount</th>
                  <th class="py-2.5 px-4 text-right">Min Expected</th>
                  <th class="py-2.5 px-4 text-right">Max Expected</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 text-slate-700" id="modalPredictionsBody">
                <!-- Dynamic rows -->
              </tbody>
            </table>
          </div>
        </div>

      </div>

      <!-- Modal Footer -->
      <div class="flex justify-end items-center px-6 py-4 border-t border-slate-100 bg-slate-50">
        <button type="button" id="modelLogModalCloseBtn" class="bg-slate-900 hover:bg-slate-800 text-white text-xs px-4 py-2 rounded-lg font-medium shadow transition-colors">
          Close Details
        </button>
      </div>

    </div>
  </div>
</div>

<!-- ============================================================ -->
<!-- SECTION 4: ARIMA RESULTS & ERROR METRICS DISPLAY              -->
<!-- ============================================================ -->
<div id="arimaResultsSection" class="<?= $summary ? '' : 'hidden' ?>">
  <div class="mt-8 rounded-xl border border-slate-200 bg-slate-50 p-5 shadow-sm">
    <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
      <div>
        <div class="text-xs uppercase tracking-widest font-bold text-teal-700 flex items-center gap-1.5">
          <i class="fas fa-robot"></i>
          <span>What The ARIMA Model Says</span>
        </div>
        <p class="mt-2 text-lg font-medium text-slate-900" id="arimaIntroText"><?= h($summary['intro'] ?? '') ?></p>
        <div class="mt-2 text-sm text-slate-600" id="arimaHistoryMeta">
          <?php if ($summary): ?>
            Based on <?= h($summary['history_points']) ?> days of history from <?= h($summary['history_start']) ?> to <?= h($summary['history_end']) ?>, with the most recent <?= h($summary['training_points'] ?? $summary['history_points']) ?> days used for model fitting.
          <?php endif; ?>
        </div>
        <div id="arimaDataSourceNotice" class="mt-3 text-xs font-semibold rounded-lg border px-3 py-2 <?= $dataSource === 'demo' ? 'text-amber-900 bg-amber-50 border-amber-200' : 'text-slate-700 bg-white border-slate-200' ?>">
          <?= $dataSource === 'demo'
              ? 'SYNTHETIC DEMO DATA — for demonstration only; not for operational decisions.'
              : 'Source: operational tables, which may contain seeded or test records. Forecasts remain experimental until validated.' ?>
        </div>
      </div>
      <div class="print:hidden">
        <button class="bg-slate-900 hover:bg-slate-800 text-white px-4 py-2 rounded-lg text-sm font-semibold shadow transition" type="button" onclick="window.print()">
          <i class="fas fa-print mr-1.5 text-xs"></i> Print Forecast
        </button>
      </div>
    </div>
  </div>

  <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 sm:gap-6 mt-6">
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Average Per Day</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaAvgPerDay"><?= h(number_format((float)($summary['forecast_average'] ?? 0), 1)) ?></div>
      <div class="text-sm text-slate-500 mt-1" id="arimaUnitExpected"><?= h($unitLabel) ?> expected each day</div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Expected Total</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaExpectedTotal"><?= h(number_format((float)($summary['expected_total'] ?? 0), 1)) ?></div>
      <div class="text-sm text-slate-500 mt-1" id="arimaHorizonDays">Across <?= h($horizon) ?> days</div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Busiest Day (Peak)</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaPeakValue"><?= h(number_format((float)($summary['peak_value'] ?? 0), 1)) ?></div>
      <div class="text-sm text-slate-500 mt-1" id="arimaPeakDate"><?= h($summary['peak_date'] ?? '--') ?></div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Compared To Recent Days</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaRecentAvg"><?= h(number_format((float)($summary['recent_average'] ?? 0), 1)) ?></div>
      <div class="text-sm text-slate-500 mt-1">Recent daily average</div>
    </div>
  </div>

  <!-- Rolling, held-out backtest metrics -->
  <div class="mt-6 bg-white p-6 rounded-xl shadow border-l-4 border-teal-600 border border-slate-100" id="arimaMetricsCard">
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 pb-4 border-b border-slate-150">
      <div>
        <div class="flex items-center gap-2">
          <span class="text-xs font-bold uppercase tracking-wider text-teal-800 bg-teal-50 px-2.5 py-0.5 rounded border border-teal-200">
            <i class="fas fa-microchip mr-1"></i> Rolling Backtest
          </span>
          <span class="text-xs text-slate-400">Held-out predictions vs weekly baseline</span>
        </div>
        <h3 class="text-xl font-bold text-slate-900 mt-1">Out-of-Sample Error: MAE, RMSE &amp; MAPE</h3>
        <p class="text-sm text-slate-500 mt-0.5" id="arimaTrainingCountMeta">
          <?php if ($metrics && ($metrics['status'] ?? '') === 'evaluated'): ?>
            <?= (int)$metrics['folds'] ?> rolling test windows, <?= (int)$metrics['test_points'] ?> held-out days at <?= (int)$metrics['horizon'] ?>-day horizon.
          <?php else: ?>
            <?= h($metrics['message'] ?? 'Backtest unavailable; these forecasts are not accuracy-validated.') ?>
          <?php endif; ?>
          <?php if ($result && !empty($result['data_quality']['imputed_zero_days'])): ?>
            <?= (int)$result['data_quality']['imputed_zero_days'] ?> missing dates were treated as zero; verify they represent no activity.
          <?php endif; ?>
          <span class="block">Missing dates are treated as zero activity; confirm this matches the clinic's recording practice.</span>
        </p>
      </div>
      <div class="flex items-center gap-3">
        <?php
          $assessment = $metrics['assessment'] ?? '';
          $ratingText = $assessment === 'better_than_baseline'
              ? 'Better than baseline'
              : ($assessment === 'not_better_than_baseline'
                  ? 'Not better than baseline'
                  : ($assessment === 'tie_with_baseline' ? 'Tied with baseline' : 'Not validated'));
          $badgeBg = $assessment === 'better_than_baseline'
              ? 'bg-emerald-50 text-emerald-800 border-emerald-300'
              : ($assessment === 'not_better_than_baseline' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-slate-50 text-slate-700 border-slate-300');
        ?>
        <div class="text-left md:text-right">
          <div class="text-xs text-slate-400 uppercase tracking-widest font-medium">Baseline comparison</div>
          <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold border mt-0.5 <?= $badgeBg ?>" id="arimaRatingBadge">
            <span class="h-2 w-2 rounded-full bg-current"></span>
            <span id="arimaRatingText"><?= h($ratingText) ?></span>
          </span>
        </div>
      </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-6 mt-6">
      <!-- MAE Card -->
      <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-5 relative overflow-hidden group hover:border-teal-400 transition-all">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase font-bold tracking-wider text-slate-500">Mean Absolute Error</span>
          <span class="text-xs font-mono px-2 py-0.5 rounded bg-white text-slate-700 border border-slate-200 shadow-2xs font-semibold">MAE</span>
        </div>
        <div class="text-3xl font-extrabold text-slate-900 mt-3 font-mono">
          <span id="arimaMaeVal"><?= isset($metrics['mae']) ? h(number_format((float)$metrics['mae'], 2)) : '--' ?></span>
          <span class="text-sm font-normal text-slate-500 font-sans arima-unit-label"><?= h($unitLabel) ?></span>
        </div>
        <p class="text-xs text-slate-600 mt-2 leading-relaxed" id="arimaMaeDesc">
          Mean absolute error on held-out days: <strong id="arimaMaeStrong"><?= isset($metrics['mae']) ? h(number_format((float)$metrics['mae'], 2)) : '--' ?></strong> <span class="arima-unit-label"><?= h($unitLabel) ?></span>.
        </p>
      </div>

      <!-- RMSE Card -->
      <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-5 relative overflow-hidden group hover:border-teal-400 transition-all">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase font-bold tracking-wider text-slate-500">Root Mean Squared Error</span>
          <span class="text-xs font-mono px-2 py-0.5 rounded bg-white text-slate-700 border border-slate-200 shadow-2xs font-semibold">RMSE</span>
        </div>
        <div class="text-3xl font-extrabold text-slate-900 mt-3 font-mono">
          <span id="arimaRmseVal"><?= isset($metrics['rmse']) ? h(number_format((float)$metrics['rmse'], 2)) : '--' ?></span>
          <span class="text-sm font-normal text-slate-500 font-sans arima-unit-label"><?= h($unitLabel) ?></span>
        </div>
        <p class="text-xs text-slate-600 mt-2 leading-relaxed">
          Measures residual spread; penalizes large sudden demand spikes or outlier days more heavily.
        </p>
      </div>

      <!-- MAPE Card -->
      <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-5 relative overflow-hidden group hover:border-teal-400 transition-all">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase font-bold tracking-wider text-slate-500">Mean Absolute Percentage Error</span>
          <span class="text-xs font-mono px-2 py-0.5 rounded bg-white text-slate-700 border border-slate-200 shadow-2xs font-semibold">MAPE</span>
        </div>
        <div class="text-3xl font-extrabold text-slate-900 mt-3 font-mono">
          <span id="arimaMapeVal"><?= isset($metrics['mape']) ? h(number_format((float)$metrics['mape'], 2)) . '%' : '--' ?></span>
        </div>
        <p class="text-xs text-slate-600 mt-2 leading-relaxed">
          Average percentage error on held-out days; zero-activity days are excluded.
        </p>
      </div>

      <!-- Weekly baseline card -->
      <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-5 relative overflow-hidden group hover:border-teal-400 transition-all">
        <div class="flex items-center justify-between">
          <span class="text-xs uppercase font-bold tracking-wider text-slate-500">Weekly Baseline MAE</span>
          <span class="text-xs font-mono px-2 py-0.5 rounded bg-white text-slate-700 border border-slate-200 shadow-2xs font-semibold">MAE</span>
        </div>
        <div class="text-3xl font-extrabold text-slate-900 mt-3 font-mono">
          <span id="arimaBaselineMaeVal"><?= isset($metrics['baseline_mae']) ? h(number_format((float)$metrics['baseline_mae'], 2)) : '--' ?></span>
          <span class="text-sm font-normal text-slate-500 font-sans arima-unit-label"><?= h($unitLabel) ?></span>
        </div>
        <p class="text-xs text-slate-600 mt-2 leading-relaxed">
          Same weekday as the previous week. Lower MAE is better; compare this with ARIMA's held-out MAE.
        </p>
        <div class="mt-4 pt-3 border-t border-slate-200 text-[11px] text-slate-500 flex items-center justify-between font-mono">
          <span id="arimaSkillMeta"><?= isset($metrics['mae_skill_percent']) ? h(number_format((float)$metrics['mae_skill_percent'], 1)) . '% lower MAE' : 'No backtest comparison' ?></span>
          <span class="text-teal-600 font-semibold">Naive benchmark</span>
        </div>
      </div>
    </div>
  </div>

  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mt-6">
    <div class="xl:col-span-2 bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="flex items-center justify-between mb-3">
        <div class="text-sm font-semibold text-slate-800">Historical Telemetry &amp; ARIMA Forecast Range</div>
        <span class="text-xs text-slate-400">80% Prediction Intervals</span>
      </div>
      <div class="h-72">
        <canvas id="forecastChart"></canvas>
      </div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Planning Notes</div>
      <ul class="mt-4 space-y-3 text-sm text-slate-700" id="arimaPlanningNotes">
        <?php if ($summary && !empty($planningNotes)): ?>
          <?php foreach ($planningNotes as $note): ?>
            <li class="border-b border-slate-100 pb-3 last:border-b-0 last:pb-0"><?= h($note) ?></li>
          <?php endforeach; ?>
        <?php endif; ?>
      </ul>
    </div>
  </div>

  <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Next 7 Days</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaFirstWeekAvg"><?= isset($firstWeekAverage) ? h(number_format($firstWeekAverage, 1)) : '--' ?></div>
      <div class="text-sm text-slate-500 mt-1"><span class="arima-unit-label"><?= h($unitLabel) ?></span> per day</div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Rest Of Forecast Horizon</div>
      <div class="text-2xl font-bold mt-2 text-slate-900" id="arimaLaterAvg"><?= isset($laterAverage) ? h(number_format($laterAverage, 1)) : '--' ?></div>
      <div class="text-sm text-slate-500 mt-1"><span class="arima-unit-label"><?= h($unitLabel) ?></span> per day</div>
    </div>
  </div>

  <div class="grid grid-cols-1 xl:grid-cols-3 gap-6 mt-6">
    <div class="xl:col-span-2 bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="flex items-center justify-between">
        <div>
          <div class="text-xs uppercase tracking-widest text-slate-400 font-semibold">Daily Projections</div>
          <div class="text-lg font-bold text-slate-900 mt-1">Next Few Days At A Glance</div>
        </div>
        <div class="text-xs text-slate-500" id="arimaUpcomingHeader">Showing <?= !empty($forecastRows) ? min(6, count($forecastRows)) . ' of ' . count($forecastRows) : 'upcoming' ?> forecast days</div>
      </div>
      <div class="mt-4 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3.5" id="arimaUpcomingCards">
        <?php if (!empty($forecastRows)): ?>
          <?php foreach (array_slice($forecastRows, 0, 6) as $row): ?>
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <div class="text-xs uppercase tracking-widest text-slate-400 font-semibold"><?= h($row['date']) ?></div>
              <div class="text-2xl font-bold mt-1.5 text-slate-900"><?= h(number_format($row['value'], 1)) ?></div>
              <div class="text-xs text-slate-500 mt-1"><?= h($unitLabel) ?> expected</div>
              <div class="text-[11px] text-slate-400 mt-2 font-mono">Range: <?= h(number_format($row['lower'], 1)) ?> to <?= h(number_format($row['upper'], 1)) ?></div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
    <div class="bg-white p-5 rounded-xl shadow border border-slate-100">
      <div class="text-xs uppercase tracking-widest text-slate-500 font-semibold">Report Summary</div>
      <ul class="mt-4 space-y-3 text-xs text-slate-700" id="arimaReportSummary">
        <li class="border-b border-slate-100 pb-2.5">Forecast generated on <?= h($result['generated_on'] ?? date('Y-m-d')) ?>.</li>
        <li class="border-b border-slate-100 pb-2.5">Series selected: <?= h($seriesOptions[$seriesKey] ?? $seriesKey) ?>.</li>
        <li class="border-b border-slate-100 pb-2.5">Planning horizon: <?= h($horizon) ?> days.</li>
        <li>Use this statistical projection for staffing, clinical inventory preparation, and scheduling.</li>
      </ul>
    </div>
  </div>
</div>

<script>
  let forecastChartInstance = null;

  function initOrUpdateForecastChart(historyRows, forecastRows) {
    const canvas = document.getElementById('forecastChart');
    if (!canvas) return;

    const historyLabels = historyRows.map((row) => row.date);
    const forecastLabels = forecastRows.map((row) => row.date);
    const labels = [...historyLabels, ...forecastLabels];

    const historyValues = historyRows.map((row) => Number(row.value));
    const forecastValues = forecastRows.map((row) => Number(row.value));
    const lowerValues = forecastRows.map((row) => Number(row.lower));
    const upperValues = forecastRows.map((row) => Number(row.upper));
    const lastHistoryValue = historyValues.length ? historyValues[historyValues.length - 1] : null;

    const historyDataset = [...historyValues, ...Array(forecastValues.length).fill(null)];
    const forecastDataset = [...Array(Math.max(historyValues.length - 1, 0)).fill(null), lastHistoryValue, ...forecastValues];
    const lowerDataset = [...Array(historyValues.length).fill(null), ...lowerValues];
    const upperDataset = [...Array(historyValues.length).fill(null), ...upperValues];

    if (forecastChartInstance) {
      forecastChartInstance.destroy();
    }

    forecastChartInstance = new Chart(canvas, {
      type: 'line',
      data: {
        labels,
        datasets: [
          {
            label: 'Actual Telemetry',
            data: historyDataset,
            borderColor: '#0f172a',
            backgroundColor: 'rgba(15,23,42,0.08)',
            tension: 0.25,
            pointRadius: 1.5,
            borderWidth: 2
          },
          {
            label: 'Lower Bound (80% PI)',
            data: lowerDataset,
            borderColor: 'rgba(14,165,164,0)',
            backgroundColor: 'rgba(14,165,164,0.12)',
            pointRadius: 0,
            borderWidth: 0
          },
          {
            label: 'Upper Bound (80% PI)',
            data: upperDataset,
            borderColor: 'rgba(14,165,164,0)',
            backgroundColor: 'rgba(14,165,164,0.12)',
            pointRadius: 0,
            borderWidth: 0,
            fill: '-1'
          },
          {
            label: 'ARIMA Forecast',
            data: forecastDataset,
            borderColor: '#0ea5a4',
            backgroundColor: 'rgba(14,165,164,0.08)',
            tension: 0.3,
            pointRadius: 2,
            borderDash: [5, 4],
            borderWidth: 2.5
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom' }
        },
        scales: {
          x: { ticks: { maxTicksLimit: 12 } },
          y: { beginAtZero: true }
        }
      }
    });
  }

  <?php if ($summary && !empty($historyRows) && !empty($forecastRows)): ?>
    initOrUpdateForecastChart(<?= json_encode($historyRows) ?>, <?= json_encode($forecastRows) ?>);
  <?php endif; ?>

  // ============================================================
  // ASYNC ARIMA MODEL RUNNER WITH SWEETALERT LOADING
  // ============================================================
  document.addEventListener('DOMContentLoaded', function () {
    const arimaResultsSection = document.getElementById('arimaResultsSection');
    const arimaResultsPlacement = document.getElementById('arimaResultsPlacement');
    if (arimaResultsSection && arimaResultsPlacement) {
      arimaResultsPlacement.after(arimaResultsSection);
    }

    const arimaForm = document.getElementById('arimaForecastForm');
    if (!arimaForm) return;

    arimaForm.addEventListener('submit', function (e) {
      e.preventDefault();

      const seriesKey = arimaForm.querySelector('select[name="series_key"]').value;
      const horizon = arimaForm.querySelector('input[name="horizon"]').value || '30';
      const dataSource = arimaForm.querySelector('select[name="data_source"]').value;
      const unit = snapshotUnitMap[seriesKey] || 'items';
      const label = snapshotSeriesLabelMap[seriesKey] || seriesKey;

      if (typeof Swal !== 'undefined') {
        Swal.fire({
          title: 'Training ARIMA Model...',
          html: `
            <div class="py-2 text-center text-sm text-slate-600">
              <div class="mb-3 inline-flex p-3.5 rounded-full bg-teal-50 text-teal-600 border border-teal-200 shadow-2xs">
                <i class="fas fa-brain fa-spin text-2xl"></i>
              </div>
              <p class="font-bold text-slate-800 text-base">Fitting auto-ARIMA for ${label}</p>
              <p class="text-xs text-slate-400 mt-1">Running rolling held-out backtests and calculating 80% prediction intervals across ${horizon} days...</p>
            </div>
          `,
          allowOutsideClick: false,
          allowEscapeKey: false,
          showConfirmButton: false,
          didOpen: () => {
            Swal.showLoading();
          }
        });
      }

      const body = new URLSearchParams({
        series_key: seriesKey,
        horizon: horizon,
        data_source: dataSource
      });

      fetch('/HealthLogs/public/forecast_run.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body
      })
        .then(response => response.json().then(data => ({ ok: response.ok, data })))
        .then(({ ok, data }) => {
          if (!ok || data.error || !data.summary || !data.forecast) {
            throw new Error(data.error || 'Failed to generate ARIMA forecast.');
          }

          const summary = data.summary || {};
          const metrics = data.metrics || summary;
          const forecast = data.forecast || [];
          const history = data.history || [];

          if (Number(data.horizon) !== Number(horizon) || forecast.length !== Number(horizon)) {
            throw new Error(`ARIMA returned ${forecast.length} forecast days instead of the requested ${horizon}.`);
          }

          // 1. Update text & summary values
          document.getElementById('arimaIntroText').textContent = summary.intro || '';
          document.getElementById('arimaHistoryMeta').textContent = `Based on ${summary.history_points || history.length} days of history from ${summary.history_start || '--'} to ${summary.history_end || '--'}, with the most recent ${summary.training_points || history.length} days used for model fitting.`;
          const sourceNotice = document.getElementById('arimaDataSourceNotice');
          sourceNotice.textContent = data.is_demo
            ? 'SYNTHETIC DEMO DATA — for demonstration only; not for operational decisions.'
            : 'Source: operational tables, which may contain seeded or test records. Forecasts remain experimental until validated.';
          sourceNotice.className = `mt-3 text-xs font-semibold rounded-lg border px-3 py-2 ${data.is_demo ? 'text-amber-900 bg-amber-50 border-amber-200' : 'text-slate-700 bg-white border-slate-200'}`;

          document.getElementById('arimaAvgPerDay').textContent = Number(summary.forecast_average || 0).toFixed(1);
          document.getElementById('arimaUnitExpected').textContent = `${unit} expected each day`;
          document.getElementById('arimaExpectedTotal').textContent = Number(summary.expected_total || 0).toFixed(1);
          document.getElementById('arimaHorizonDays').textContent = `Across ${horizon} days`;
          document.getElementById('arimaPeakValue').textContent = Number(summary.peak_value || 0).toFixed(1);
          document.getElementById('arimaPeakDate').textContent = summary.peak_date || '--';
          document.getElementById('arimaRecentAvg').textContent = Number(summary.recent_average || 0).toFixed(1);

          // 2. Update error metrics
          document.querySelectorAll('.arima-unit-label').forEach(el => el.textContent = unit);
          const maeValue = metrics.mae !== undefined && metrics.mae !== null ? Number(metrics.mae).toFixed(2) : '--';
          document.getElementById('arimaMaeVal').textContent = maeValue;
          document.getElementById('arimaMaeStrong').textContent = maeValue;
          document.getElementById('arimaRmseVal').textContent = metrics.rmse !== undefined && metrics.rmse !== null ? Number(metrics.rmse).toFixed(2) : '--';
          document.getElementById('arimaMapeVal').textContent = metrics.mape !== undefined && metrics.mape !== null ? `${Number(metrics.mape).toFixed(2)}%` : '--';
          document.getElementById('arimaBaselineMaeVal').textContent = metrics.baseline_mae !== undefined && metrics.baseline_mae !== null ? Number(metrics.baseline_mae).toFixed(2) : '--';
          document.getElementById('arimaSkillMeta').textContent = metrics.mae_skill_percent !== undefined && metrics.mae_skill_percent !== null ? `${Number(metrics.mae_skill_percent).toFixed(1)}% lower MAE` : 'No backtest comparison';
          const evaluated = metrics.status === 'evaluated';
          document.getElementById('arimaTrainingCountMeta').textContent = evaluated
            ? `${metrics.folds} rolling test windows, ${metrics.test_points} held-out days at ${metrics.horizon}-day horizon.${data.data_quality && data.data_quality.imputed_zero_days ? ` ${data.data_quality.imputed_zero_days} missing dates were treated as zero; verify they represent no activity.` : ''}`
            : (metrics.message || 'Backtest unavailable; these forecasts are not accuracy-validated.');
          if (data.is_demo) {
            document.getElementById('arimaTrainingCountMeta').textContent = `DEMO DATA — not for operational decisions. ${document.getElementById('arimaTrainingCountMeta').textContent}`;
          }

          const assessment = metrics.assessment || '';
          const rating = assessment === 'better_than_baseline'
            ? 'Better than baseline'
            : (assessment === 'not_better_than_baseline'
              ? 'Not better than baseline'
              : (assessment === 'tie_with_baseline' ? 'Tied with baseline' : 'Not validated'));
          document.getElementById('arimaRatingText').textContent = rating;
          document.getElementById('arimaRatingBadge').className = `inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold border mt-0.5 ${assessment === 'better_than_baseline' ? 'bg-emerald-50 text-emerald-800 border-emerald-300' : (assessment === 'not_better_than_baseline' ? 'bg-amber-50 text-amber-800 border-amber-300' : 'bg-slate-50 text-slate-700 border-slate-300')}`;

          // 3. Update planning notes & averages
          const firstWeek = forecast.slice(0, Math.min(7, forecast.length));
          const laterPeriod = forecast.length > 7 ? forecast.slice(7) : [];
          const firstWeekAvg = firstWeek.length ? (firstWeek.reduce((a, b) => a + Number(b.value), 0) / firstWeek.length) : 0;
          const laterAvg = laterPeriod.length ? (laterPeriod.reduce((a, b) => a + Number(b.value), 0) / laterPeriod.length) : Number(summary.forecast_average || 0);

          document.getElementById('arimaFirstWeekAvg').textContent = firstWeekAvg.toFixed(1);
          document.getElementById('arimaLaterAvg').textContent = laterAvg.toFixed(1);

          const changeVsRecent = Number(summary.forecast_average || 0) - Number(summary.recent_average || 0);
          const changeWord = Math.abs(changeVsRecent) < 0.5 ? 'about the same as' : (changeVsRecent > 0 ? 'higher than' : 'lower than');

          document.getElementById('arimaPlanningNotes').innerHTML = `
            <li class="border-b border-slate-100 pb-3">Plan for around <strong>${Number(summary.forecast_average || 0).toFixed(1)} ${unit}</strong> per day.</li>
            <li class="border-b border-slate-100 pb-3">That is <strong>${changeWord}</strong> the recent daily average of ${Number(summary.recent_average || 0).toFixed(1)}.</li>
            <li class="border-b border-slate-100 pb-3">The peak single-day projection is <strong>${Number(summary.peak_value || 0).toFixed(1)}</strong> on ${summary.peak_date || '--'}.</li>
          `;

          // 4. Update upcoming daily cards
          const upcomingSlice = forecast.slice(0, 6);
          document.getElementById('arimaUpcomingHeader').textContent = `Showing ${upcomingSlice.length} of ${forecast.length} forecast days`;
          document.getElementById('arimaUpcomingCards').innerHTML = upcomingSlice.map(r => `
            <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5">
              <div class="text-xs uppercase tracking-widest text-slate-400 font-semibold">${r.date}</div>
              <div class="text-2xl font-bold mt-1.5 text-slate-900">${Number(r.value).toFixed(1)}</div>
              <div class="text-xs text-slate-500 mt-1">${unit} expected</div>
              <div class="text-[11px] text-slate-400 mt-2 font-mono">Range: ${Number(r.lower).toFixed(1)} to ${Number(r.upper).toFixed(1)}</div>
            </div>
          `).join('');

          // 5. Update report summary list
          document.getElementById('arimaReportSummary').innerHTML = `
            <li class="border-b border-slate-100 pb-2.5">Forecast generated on ${data.generated_on || new Date().toISOString().split('T')[0]}.</li>
            <li class="border-b border-slate-100 pb-2.5">Series selected: ${label}.</li>
            <li class="border-b border-slate-100 pb-2.5">Planning horizon: ${horizon} days.</li>
            <li class="border-b border-slate-100 pb-2.5">Fitted Model: <strong>ARIMA${summary.model || '(auto)'}</strong>.</li>
            <li>Forecasts are experimental; validate against representative records before operational use.</li>
          `;

          // 6. Reveal section and update chart
          const resultsSection = document.getElementById('arimaResultsSection');
          resultsSection.classList.remove('hidden');
          initOrUpdateForecastChart(history, forecast);

          // 7. Smooth scroll into view
          resultsSection.scrollIntoView({ behavior: 'smooth', block: 'start' });

          if (typeof Swal !== 'undefined') {
            Swal.close();
            const Toast = Swal.mixin({
              toast: true,
              position: 'top-end',
              showConfirmButton: false,
              timer: 4000,
              timerProgressBar: true
            });
            Toast.fire({
              icon: 'success',
              title: `ARIMA Model Fitted: ARIMA${summary.model || ''} (${horizon} Days)`
            });
          }
        })
        .catch(err => {
          if (typeof Swal !== 'undefined') {
            Swal.fire({
              icon: 'error',
              title: 'ARIMA Forecast Failed',
              text: err.message || 'An error occurred while running the ARIMA model.'
            });
          } else {
            alert(err.message || 'Failed to generate forecast.');
          }
        });
    });
  });
</script>

<script>
  const snapshotSeriesLabelMap = <?= json_encode($seriesOptions) ?>;
  const snapshotUnitMap = <?= json_encode($seriesUnits) ?>;
  const snapshotSeriesInput = document.querySelector('select[name="series_key"]');
  const snapshotHorizonInput = document.querySelector('input[name="horizon"]');
  const snapshotSourceInput = document.querySelector('select[name="data_source"]');
  const snapshotIntroEl = document.getElementById('snapshotIntro');
  const snapshotMetaEl = document.getElementById('snapshotMeta');
  const snapshotAverageEl = document.getElementById('snapshotAverage');
  const snapshotUnitEl = document.getElementById('snapshotUnit');
  const snapshotPeakEl = document.getElementById('snapshotPeak');
  const snapshotPeakDateEl = document.getElementById('snapshotPeakDate');
  const snapshotTotalEl = document.getElementById('snapshotTotal');
  const snapshotHorizonEl = document.getElementById('snapshotHorizon');
  const snapshotDaysEl = document.getElementById('snapshotDays');
  const snapshotSummaryEl = document.getElementById('snapshotSummary');

  function renderSnapshotError(message) {
    snapshotIntroEl.textContent = message;
    snapshotAverageEl.textContent = '--';
    snapshotUnitEl.textContent = '--';
    snapshotPeakEl.textContent = '--';
    snapshotPeakDateEl.textContent = '--';
    snapshotTotalEl.textContent = '--';
    snapshotHorizonEl.textContent = '--';
    snapshotDaysEl.innerHTML = '';
    snapshotSummaryEl.innerHTML = '<li>Forecast snapshot is not available right now.</li>';
  }

  function renderSnapshot(data, seriesKey, horizon) {
    const summary = data.summary || {};
    const rows = (data.forecast || []).slice(0, 6);
    const unit = snapshotUnitMap[seriesKey] || 'items';
    const label = snapshotSeriesLabelMap[seriesKey] || seriesKey;

    snapshotIntroEl.textContent = summary.intro || 'Quick forecast ready.';
    snapshotMetaEl.textContent = `${label} for the next ${horizon} days${data.data_source === 'demo' ? ' · SYNTHETIC DEMO' : ' · Operational tables (may include test data)'}`;
    snapshotAverageEl.textContent = Number(summary.forecast_average || 0).toFixed(1);
    snapshotUnitEl.textContent = `${unit} expected each day`;
    snapshotPeakEl.textContent = Number(summary.peak_value || 0).toFixed(1);
    snapshotPeakDateEl.textContent = summary.peak_date || '--';
    snapshotTotalEl.textContent = Number(summary.expected_total || 0).toFixed(1);
    snapshotHorizonEl.textContent = `Across ${horizon} days`;

    snapshotDaysEl.innerHTML = rows.map((row) => `
      <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
        <div class="text-xs uppercase tracking-widest text-slate-400">${row.date}</div>
        <div class="text-2xl font-semibold mt-2">${Number(row.value).toFixed(1)}</div>
        <div class="text-sm text-slate-500 mt-1">${unit} expected</div>
        <div class="text-xs text-slate-400 mt-3">Range: ${Number(row.lower).toFixed(1)} to ${Number(row.upper).toFixed(1)}</div>
      </div>
    `).join('');

    snapshotSummaryEl.innerHTML = [
      `Forecast generated on ${data.generated_on || '--'}.`,
      `Series selected: ${label}${data.data_source === 'demo' ? ' (synthetic demo)' : ''}.`,
      `Planning horizon: ${horizon} days.`,
      'This quick projection has no held-out accuracy evaluation and is for demonstration only.',
      'Missing dates are treated as zero activity; confirm this matches recordkeeping.'
    ].map((line) => `<li class="border-b border-slate-100 pb-3 last:border-b-0 last:pb-0">${line}</li>`).join('');
  }

  function loadSnapshot() {
    const seriesKey = snapshotSeriesInput.value;
    const horizon = snapshotHorizonInput.value || '30';
    const dataSource = snapshotSourceInput.value;
    const body = new URLSearchParams({ series_key: seriesKey, horizon, data_source: dataSource, fast: '1' });

    fetch('/HealthLogs/public/forecast_run.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body
    })
      .then((response) => response.json())
      .then((data) => {
        if (data.error || !data.summary || !data.forecast) {
          throw new Error(data.error || 'Snapshot unavailable');
        }
        renderSnapshot(data, seriesKey, horizon);
      })
      .catch(() => {
        renderSnapshotError('Forecast snapshot is not ready yet.');
      });
  }

  snapshotSeriesInput.addEventListener('change', loadSnapshot);
  snapshotHorizonInput.addEventListener('change', loadSnapshot);
  snapshotSourceInput.addEventListener('change', loadSnapshot);
  loadSnapshot();
</script>

<script>
  const seasonalLabels = <?= json_encode(array_column($seasonalDiseaseRows, 'month_label')) ?>;
  const seasonalDatasets = <?= json_encode($seasonalDatasets) ?>;
  const monthlyTotals = <?= json_encode(array_combine(array_column($seasonalDiseaseRows, 'month_label'), array_column($seasonalDiseaseRows, 'total_cases'))) ?>;
  const diseaseTrendMonths = <?= json_encode($diseaseTrendMonths) ?>;
  const diseaseTrendLabels = <?= json_encode($diseaseTrendLabels) ?>;
  const diseaseTrendSeries = <?= json_encode($diseaseTrendSeries) ?>;
  const diseaseTrendColors = <?= json_encode($diseaseTrendColors) ?>;

  if (seasonalLabels.length && seasonalDatasets.length) {
    const maxVal = Math.max(...Object.values(monthlyTotals), 5);
    new Chart(document.getElementById('seasonalDiseaseChart'), {
      type: 'bar',
      data: {
        labels: seasonalLabels,
        datasets: seasonalDatasets
      },
      options: {
        responsive: true,
        plugins: {
          legend: {
            display: true,
            position: 'top',
            labels: {
              boxWidth: 10,
              boxHeight: 10,
              usePointStyle: true,
              pointStyle: 'circle',
              font: { size: 11 },
              padding: 12
            }
          },
          tooltip: {
            mode: 'index',
            intersect: false,
            callbacks: {
              title: function(tooltipItems) {
                const month = tooltipItems[0].label;
                const total = monthlyTotals[month] || 0;
                return `${month} • ${total} patient-condition entr${total === 1 ? 'y' : 'ies'}`;
              },
              label: function(context) {
                const val = context.raw || 0;
                if (val <= 0) return null;
                return ` ${context.dataset.label}: ${val} patient${val === 1 ? '' : 's'}`;
              }
            }
          }
        },
        scales: {
          x: {
            stacked: true,
            grid: { display: false }
          },
          y: {
            stacked: true,
            beginAtZero: true,
            suggestedMax: maxVal + 1,
            ticks: {
              precision: 0,
              stepSize: 1
            },
            title: {
              display: true,
              text: 'Distinct patients per condition (stacked)',
              font: { size: 11 }
            }
          }
        }
      }
    });
  }

  const trendDiseaseNames = Object.keys(diseaseTrendSeries || {});
  if (diseaseTrendMonths.length && trendDiseaseNames.length) {
    const datasets = trendDiseaseNames.map((name, idx) => ({
      label: name,
      data: diseaseTrendSeries[name],
      borderColor: diseaseTrendColors[name],
      backgroundColor: diseaseTrendColors[name],
      tension: 0,
      pointRadius: 3,
      borderWidth: 2
    }));

    new Chart(document.getElementById('diseaseTrendChart'), {
      type: 'line',
      data: { labels: diseaseTrendLabels, datasets },
      options: {
        responsive: true,
        plugins: { legend: { position: 'bottom' } },
        scales: {
          y: {
            beginAtZero: true,
            ticks: { precision: 0 },
            title: {
              display: true,
              text: 'Distinct patients with a recorded diagnosis'
            }
          }
        }
      }
    });
  }

  // 1. Medicine 3-Month Demand Chart
  const topDemandMeds = <?= json_encode($topDemandMeds ?? []) ?>;
  const medChartCanvas = document.getElementById('medicineForecastBarChart');
  if (medChartCanvas && topDemandMeds.length) {
    const medLabels = topDemandMeds.map(m => m.name.length > 20 ? m.name.substring(0, 18) + '...' : m.name);
    new Chart(medChartCanvas, {
      type: 'bar',
      data: {
        labels: medLabels,
        datasets: [
          {
            label: <?= json_encode($forecastMonthLabels[0] . ' (+30d)') ?>,
            data: topDemandMeds.map(m => m.forecast_m1),
            backgroundColor: 'rgba(13, 148, 136, 0.88)',
            borderColor: '#0f766e',
            borderWidth: 1,
            borderRadius: 4
          },
          {
            label: <?= json_encode($forecastMonthLabels[1] . ' (+60d)') ?>,
            data: topDemandMeds.map(m => m.forecast_m2),
            backgroundColor: 'rgba(79, 70, 229, 0.85)',
            borderColor: '#4338ca',
            borderWidth: 1,
            borderRadius: 4
          },
          {
            label: <?= json_encode($forecastMonthLabels[2] . ' (+90d)') ?>,
            data: topDemandMeds.map(m => m.forecast_m3),
            backgroundColor: 'rgba(147, 51, 234, 0.82)',
            borderColor: '#7e22ce',
            borderWidth: 1,
            borderRadius: 4
          },
          {
            label: 'Current Stock',
            data: topDemandMeds.map(m => m.current_stock),
            type: 'line',
            borderColor: '#d97706',
            backgroundColor: '#f59e0b',
            borderWidth: 2.5,
            pointRadius: 4,
            pointHoverRadius: 6,
            tension: 0.15
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            callbacks: {
              afterLabel: function(ctx) {
                const med = topDemandMeds[ctx.dataIndex];
                if (ctx.datasetIndex === 0) {
                  return `Unit: ${med.unit} | Status: ${med.status}`;
                }
                return '';
              }
            }
          }
        },
        scales: {
          x: { grid: { display: false } },
          y: { beginAtZero: true, grid: { color: 'rgba(0,0,0,0.05)' } }
        }
      }
    });
  }

  // Medicine Risk Filter Buttons, Program Filter, Search, CSV Export & RIS Print
  const medFilterBtns = document.querySelectorAll('.med-filter-btn');
  const medSearchInput = document.getElementById('medForecastSearchInput');
  const medProgramSelect = document.getElementById('medProgramFilterSelect');
  const medRows = Array.from(document.querySelectorAll('.med-row'));
  const medPagination = document.getElementById('medicineForecastPagination');
  const medicineRowsPerPage = 20;
  let medicineCurrentPage = 1;
  let medicineFilter = 'all';
  let medicineProgramFilter = 'all';
  let medicineSearchQuery = '';

  function getFilteredMedicineRows() {
    return medRows.filter(row => {
      const st = row.getAttribute('data-med-status') || '';
      const prog = row.getAttribute('data-med-program') || '';
      const searchStr = row.getAttribute('data-med-search') || '';

      let statusMatch = true;
      if (medicineFilter === 'Critical Shortage') {
        statusMatch = st === 'Critical Shortage';
      } else if (medicineFilter === 'Reorder Needed') {
        statusMatch = st === 'Reorder Needed' || st === 'Low Buffer';
      } else if (medicineFilter === 'Adequate Stock') {
        statusMatch = st === 'Adequate Stock' || st === 'Overstocked';
      }

      const programMatch = medicineProgramFilter === 'all' || prog === medicineProgramFilter;
      const searchMatch = !medicineSearchQuery || searchStr.includes(medicineSearchQuery);

      return statusMatch && programMatch && searchMatch;
    });
  }

  function renderMedicinePagination() {
    if (!medPagination) return;

    const filteredRows = getFilteredMedicineRows();
    const totalPages = Math.max(1, Math.ceil(filteredRows.length / medicineRowsPerPage));
    medicineCurrentPage = Math.min(medicineCurrentPage, totalPages);
    const start = (medicineCurrentPage - 1) * medicineRowsPerPage;

    medRows.forEach(row => row.classList.add('hidden'));
    filteredRows.slice(start, start + medicineRowsPerPage).forEach(row => row.classList.remove('hidden'));

    if (filteredRows.length <= medicineRowsPerPage) {
      medPagination.innerHTML = `<span class="text-xs text-slate-500">Showing ${filteredRows.length} of ${medRows.length} medicines</span><div></div>`;
      return;
    }

    const from = start + 1;
    const to = Math.min(start + medicineRowsPerPage, filteredRows.length);
    let paginationHtml = `<span class="text-xs text-slate-500">Showing ${from}-${to} of ${filteredRows.length} medicines</span>`;
    paginationHtml += '<div class="flex items-center gap-1">';
    paginationHtml += `<button type="button" data-med-page="${medicineCurrentPage - 1}" class="med-page-btn px-3 py-1.5 text-xs font-medium border rounded ${medicineCurrentPage === 1 ? 'text-slate-400 bg-slate-100 border-slate-200 cursor-not-allowed' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}" ${medicineCurrentPage === 1 ? 'disabled' : ''}>Previous</button>`;

    for (let page = 1; page <= totalPages; page += 1) {
      paginationHtml += `<button type="button" data-med-page="${page}" class="med-page-btn px-3 py-1.5 text-xs font-medium border rounded ${page === medicineCurrentPage ? 'text-white bg-slate-900 border-slate-900' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}">${page}</button>`;
    }

    paginationHtml += `<button type="button" data-med-page="${medicineCurrentPage + 1}" class="med-page-btn px-3 py-1.5 text-xs font-medium border rounded ${medicineCurrentPage === totalPages ? 'text-slate-400 bg-slate-100 border-slate-200 cursor-not-allowed' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}" ${medicineCurrentPage === totalPages ? 'disabled' : ''}>Next</button>`;
    paginationHtml += '</div>';
    medPagination.innerHTML = paginationHtml;

    medPagination.querySelectorAll('.med-page-btn').forEach(button => {
      button.addEventListener('click', function() {
        medicineCurrentPage = Number(this.getAttribute('data-med-page'));
        renderMedicinePagination();
      });
    });
  }

  medFilterBtns.forEach(btn => {
    btn.addEventListener('click', function() {
      medicineFilter = this.getAttribute('data-med-filter');
      medicineCurrentPage = 1;
      
      medFilterBtns.forEach(b => {
        b.classList.remove('bg-slate-900', 'text-white', 'font-semibold');
        b.classList.add('bg-slate-100', 'text-slate-700');
      });
      this.classList.remove('bg-slate-100', 'text-slate-700');
      this.classList.add('bg-slate-900', 'text-white', 'font-semibold');

      renderMedicinePagination();
    });
  });

  if (medSearchInput) {
    medSearchInput.addEventListener('input', function() {
      medicineSearchQuery = this.value.trim().toLowerCase();
      medicineCurrentPage = 1;
      renderMedicinePagination();
    });
  }

  if (medProgramSelect) {
    medProgramSelect.addEventListener('change', function() {
      medicineProgramFilter = this.value;
      medicineCurrentPage = 1;
      renderMedicinePagination();
    });
  }

  // Export Reorder CSV
  const exportCsvBtn = document.getElementById('exportMedReorderCsvBtn');
  if (exportCsvBtn) {
    exportCsvBtn.addEventListener('click', function() {
      const reorderRows = medRows.filter(r => Number(r.getAttribute('data-med-reorder') || 0) > 0);
      const targetRows = reorderRows.length > 0 ? reorderRows : medRows;
      const headers = ['Medicine Name', 'Generic Name', 'Clinical Program', 'Unit', 'Current Stock', 'Days of Supply', 'Near-Expiry (90d)', '90-Day Forecast Demand', 'Stock Status', 'Suggested Reorder Qty'];
      const csvLines = [headers.join(',')];

      targetRows.forEach(r => {
        const vals = [
          r.getAttribute('data-med-name') || '',
          r.getAttribute('data-med-generic') || '',
          r.getAttribute('data-med-program') || '',
          r.getAttribute('data-med-unit') || '',
          r.getAttribute('data-med-stock') || '0',
          r.getAttribute('data-med-days') || '',
          r.getAttribute('data-med-nearexp') || '0',
          r.getAttribute('data-med-demand3m') || '0',
          r.getAttribute('data-med-status') || '',
          r.getAttribute('data-med-reorder') || '0'
        ].map(v => `"${String(v).replace(/"/g, '""')}"`);
        csvLines.push(vals.join(','));
      });

      const blob = new Blob([csvLines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `Medicine_Reorder_Forecast_${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    });
  }

  // Print Requisition & Issue Slip (RIS)
  const printRisBtn = document.getElementById('printMedReorderRisBtn');
  if (printRisBtn) {
    printRisBtn.addEventListener('click', function() {
      const reorderRows = medRows.filter(r => Number(r.getAttribute('data-med-reorder') || 0) > 0);
      const targetRows = reorderRows.length > 0 ? reorderRows : medRows;
      const todayStr = new Date().toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });

      let rowsHtml = '';
      targetRows.forEach((r, idx) => {
        rowsHtml += `
          <tr>
            <td style="text-align:center;">${idx + 1}</td>
            <td><strong>${r.getAttribute('data-med-name')}</strong><br><small style="color:#555;">${r.getAttribute('data-med-generic')} (${r.getAttribute('data-med-program')})</small></td>
            <td style="text-align:center;">${r.getAttribute('data-med-unit')}</td>
            <td style="text-align:right;">${Number(r.getAttribute('data-med-stock')).toLocaleString()}</td>
            <td style="text-align:right;">${Number(r.getAttribute('data-med-demand3m')).toLocaleString()}</td>
            <td style="text-align:center;">${r.getAttribute('data-med-status')}</td>
            <td style="text-align:right;font-weight:bold;">+${Number(r.getAttribute('data-med-reorder')).toLocaleString()}</td>
          </tr>
        `;
      });

      const win = window.open('', '_blank', 'width=900,height=700');
      if (!win) return;
      win.document.write(`
        <!DOCTYPE html>
        <html>
        <head>
          <title>Medicine Requisition & Issue Slip (RIS) - ${todayStr}</title>
          <style>
            body { font-family: Arial, sans-serif; color: #1e293b; margin: 28px; font-size: 12px; }
            .header { text-align: center; border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 16px; }
            .header h2 { margin: 0; font-size: 18px; color: #0f766e; text-transform: uppercase; }
            .header p { margin: 4px 0 0; color: #475569; font-size: 11px; }
            .meta { display: flex; justify-content: space-between; margin-bottom: 14px; font-size: 12px; }
            table { width: 100%; border-collapse: collapse; margin-top: 8px; }
            th, td { border: 1px solid #cbd5e1; padding: 7px 8px; font-size: 11.5px; }
            th { background: #f1f5f9; text-transform: uppercase; font-size: 10.5px; color: #334155; }
            .sigs { display: flex; justify-content: space-between; margin-top: 42px; gap: 24px; }
            .sig-box { flex: 1; text-align: center; border-top: 1px solid #334155; padding-top: 6px; font-size: 11px; }
            @media print { .no-print { display: none; } }
          </style>
        </head>
        <body>
          <div class="no-print" style="text-align:right;margin-bottom:10px;">
            <button onclick="window.print()" style="background:#0f766e;color:#fff;border:none;padding:8px 16px;border-radius:6px;cursor:pointer;font-weight:bold;">Print Slip</button>
          </div>
          <div class="header">
            <h2>Barangay Health Center — Requisition &amp; Issue Slip (RIS)</h2>
            <p>90-Day Medicine Demand Forecast &amp; Safety Buffer Procurement Schedule (+20% Buffer &amp; FEFO Checked)</p>
          </div>
          <div class="meta">
            <div><strong>Date Prepared:</strong> ${todayStr}</div>
            <div><strong>Forecast Horizon:</strong> <?= h(implode(' – ', [$forecastMonthLabels[0], $forecastMonthLabels[2]])) ?> (Next 90 Days)</div>
            <div><strong>Items Listed:</strong> ${targetRows.length} medicine(s)</div>
          </div>
          <table>
            <thead>
              <tr>
                <th style="width:36px;">#</th>
                <th>Medicine &amp; Generic Description</th>
                <th style="width:65px;">Unit</th>
                <th style="width:90px;">On-Hand Stock</th>
                <th style="width:105px;">90d Forecast Demand</th>
                <th style="width:115px;">Risk Classification</th>
                <th style="width:115px;">Suggested Reorder</th>
              </tr>
            </thead>
            <tbody>${rowsHtml}</tbody>
          </table>
          <div class="sigs">
            <div class="sig-box"><strong>Requested By:</strong><br><br>Rural Health Midwife / Nurse</div>
            <div class="sig-box"><strong>Reviewed By:</strong><br><br>RHU / CHO Pharmacist</div>
            <div class="sig-box"><strong>Approved By:</strong><br><br>Municipal / City Health Officer</div>
          </div>
        </body>
        </html>
      `);
      win.document.close();
    });
  }

  renderMedicinePagination();

  // 2. Patient Category 3-Month Forecast Chart
  const categoryForecastData = <?= json_encode($categoryForecast ?? []) ?>;
  const catChartCanvas = document.getElementById('categoryForecastBarChart');
  if (catChartCanvas && Object.keys(categoryForecastData).length) {
    const catKeys = Object.keys(categoryForecastData);
    const catLabels = catKeys.map(k => categoryForecastData[k].title.split(' (')[0]);
    new Chart(catChartCanvas, {
      type: 'bar',
      data: {
        labels: catLabels,
        datasets: [
          {
            label: <?= json_encode($forecastMonthLabels[0] . ' (+30d)') ?>,
            data: catKeys.map(k => categoryForecastData[k].m1),
            backgroundColor: 'rgba(251, 113, 133, 0.85)',
            borderColor: '#e11d48',
            borderWidth: 1,
            borderRadius: 4
          },
          {
            label: <?= json_encode($forecastMonthLabels[1] . ' (+60d)') ?>,
            data: catKeys.map(k => categoryForecastData[k].m2),
            backgroundColor: 'rgba(244, 63, 94, 0.85)',
            borderColor: '#be123c',
            borderWidth: 1,
            borderRadius: 4
          },
          {
            label: <?= json_encode($forecastMonthLabels[2] . ' (+90d)') ?>,
            data: catKeys.map(k => categoryForecastData[k].m3),
            backgroundColor: 'rgba(225, 29, 72, 0.85)',
            borderColor: '#9f1239',
            borderWidth: 1,
            borderRadius: 4
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            callbacks: {
              afterLabel: function(ctx) {
                const k = catKeys[ctx.dataIndex];
                const cat = categoryForecastData[k];
                if (ctx.datasetIndex === 0) {
                  return `3M Total: ${cat.total_3m} visits | ${cat.active_cohort}`;
                }
                return '';
              }
            }
          }
        },
        scales: {
          x: { grid: { display: false } },
          y: { beginAtZero: true, grid: { color: 'rgba(0,0,0,0.05)' } }
        }
      }
    });
  }

  // Model Log Modal Controls
  const modelLogModal = document.getElementById('modelLogModal');
  const modelLogModalBackdrop = document.getElementById('modelLogModalBackdrop');
  const modelLogModalClose = document.getElementById('modelLogModalClose');
  const modelLogModalCloseBtn = document.getElementById('modelLogModalCloseBtn');
  
  function openModelLogModal() {
    if (modelLogModal) modelLogModal.classList.remove('hidden');
  }

  function closeModelLogModal() {
    if (modelLogModal) modelLogModal.classList.add('hidden');
  }

  if (modelLogModalBackdrop) modelLogModalBackdrop.addEventListener('click', closeModelLogModal);
  if (modelLogModalClose) modelLogModalClose.addEventListener('click', closeModelLogModal);
  if (modelLogModalCloseBtn) modelLogModalCloseBtn.addEventListener('click', closeModelLogModal);
  
  // Show error messages using sweetalert
  document.querySelectorAll('.view-run-error-btn').forEach(btn => {
    btn.addEventListener('click', function() {
      const errorMsg = this.getAttribute('data-error-msg') || 'Unknown error occurred.';
      if (typeof Swal !== 'undefined') {
        Swal.fire({
          icon: 'error',
          title: 'Model Execution Failed',
          text: errorMsg,
          confirmButtonColor: '#0f172a'
        });
      } else {
        alert("Model Execution Failed:\n" + errorMsg);
      }
    });
  });

  // Fetch and show run details
  document.querySelectorAll('.view-run-details-btn').forEach(btn => {
    btn.addEventListener('click', function() {
      const runId = this.getAttribute('data-run-id');
      if (!runId) return;
      
      if (typeof Swal !== 'undefined') {
        Swal.fire({
          title: 'Loading Model Details',
          text: 'Retrieving parameters and results from database...',
          allowOutsideClick: false,
          showConfirmButton: false,
          didOpen: () => Swal.showLoading()
        });
      }
      
      fetch(`/HealthLogs/public/forecast_run_details.php?run_id=${runId}`)
        .then(res => {
          if (!res.ok) throw new Error('Failed to fetch details');
          return res.json();
        })
        .then(data => {
          if (typeof Swal !== 'undefined') Swal.close();
          
          // Populate run info
          const baseSeriesKey = data.run.series_key.replace(/^demo_/, '');
          const seriesName = baseSeriesKey === 'visits_total' ? 'Patient Visits' : 'Medicine Demand';
          document.getElementById('modalTitle').textContent = `Forecast Details - ${seriesName}`;
          document.getElementById('modalSubtitle').textContent = `Run ID: #${data.run.id} | Generated on ${data.run.created_at}`;
          document.getElementById('modalModelType').textContent = data.run.model_type === 'ARIMA' ? 'ARIMA (Auto-fit)' : 'Fast Average';
          document.getElementById('modalExecTime').textContent = `${data.run.execution_time_seconds || '0.000'} seconds`;
          document.getElementById('modalHistorySize').textContent = data.run.history_points ? `${data.run.history_points} days` : 'N/A';
          document.getElementById('modalTrainingPoints').textContent = data.run.training_points ? `${data.run.training_points} days` : 'N/A';
          
          // Populate accuracy & error metrics
          const maeVal = data.run.mae || (data.parameters && data.parameters.mae);
          const rmseVal = data.run.rmse || (data.parameters && data.parameters.rmse);
          const mapeVal = data.run.mape !== null && data.run.mape !== undefined
            ? data.run.mape
            : (data.parameters && data.parameters.mape);
          const metricUnit = baseSeriesKey === 'visits_total' ? 'visits' : 'units';
          
          const modalMaeEl = document.getElementById('modalMae');
          const modalRmseEl = document.getElementById('modalRmse');
          const modalMapeEl = document.getElementById('modalMape');
          const modalRatingEl = document.getElementById('modalAccuracyRating');
          
          if (modalMaeEl) modalMaeEl.textContent = (maeVal !== null && maeVal !== undefined) ? `${Number(maeVal).toFixed(2)} ${metricUnit}` : 'N/A';
          if (modalRmseEl) modalRmseEl.textContent = (rmseVal !== null && rmseVal !== undefined) ? `${Number(rmseVal).toFixed(2)} ${metricUnit}` : 'N/A';
          if (modalMapeEl) modalMapeEl.textContent = (mapeVal !== null && mapeVal !== undefined) ? `${Number(mapeVal).toFixed(2)}%` : 'N/A';
          
          if (modalRatingEl) {
            modalRatingEl.textContent = 'Historical record';
            modalRatingEl.className = 'px-2.5 py-0.5 rounded text-xs font-semibold bg-slate-100 text-slate-700 border border-slate-200';
          }
          
          // Calculate insights
          let total = 0;
          let peakVal = -1;
          let peakDate = '';
          let quietVal = Infinity;
          let quietDate = '';
          let lowerSum = 0;
          let upperSum = 0;
          
          if (data.results && data.results.length > 0) {
            data.results.forEach(res => {
              const val = Number(res.forecast_value);
              total += val;
              lowerSum += Number(res.lower_bound);
              upperSum += Number(res.upper_bound);
              
              if (val > peakVal) {
                peakVal = val;
                peakDate = res.forecast_date;
              }
              if (val < quietVal) {
                quietVal = val;
                quietDate = res.forecast_date;
              }
            });
            
            const avg = total / data.results.length;
            const avgLower = lowerSum / data.results.length;
            const avgUpper = upperSum / data.results.length;
            const unit = baseSeriesKey === 'visits_total' ? 'visits' : 'units';
            
            document.getElementById('modalInsightAvg').textContent = `${avg.toFixed(1)} ${unit} / day`;
            document.getElementById('modalInsightTotal').textContent = `${total.toFixed(0)} ${unit}`;
            document.getElementById('modalInsightHorizon').textContent = `${data.results.length} days`;
            document.getElementById('modalInsightPeak').textContent = `${peakVal.toFixed(1)} ${unit} (on ${peakDate})`;
            document.getElementById('modalInsightQuiet').textContent = `${quietVal.toFixed(1)} ${unit} (on ${quietDate})`;
            document.getElementById('modalInsightRange').textContent = `${avgLower.toFixed(1)} to ${avgUpper.toFixed(1)} ${unit}`;
          }
          
          // Render predictions table
          const resultsBody = document.getElementById('modalPredictionsBody');
          resultsBody.innerHTML = '';
          
          if (data.results && data.results.length > 0) {
            data.results.forEach(res => {
              const row = document.createElement('tr');
              row.className = 'hover:bg-slate-50/50 transition-colors';
              row.innerHTML = `
                <td class="py-2 px-4 font-semibold text-slate-600 font-mono">${res.forecast_date}</td>
                <td class="py-2 px-4 text-right font-semibold text-slate-900 font-mono">${Number(res.forecast_value).toFixed(1)}</td>
                <td class="py-2 px-4 text-right text-slate-500 font-mono">${Number(res.lower_bound).toFixed(1)}</td>
                <td class="py-2 px-4 text-right text-slate-500 font-mono">${Number(res.upper_bound).toFixed(1)}</td>
              `;
              resultsBody.appendChild(row);
            });
          } else {
            resultsBody.innerHTML = `<tr><td colspan="4" class="py-4 px-4 text-center text-slate-400">No predictions recorded.</td></tr>`;
          }
          
          openModelLogModal();
        })
        .catch(err => {
          if (typeof Swal !== 'undefined') {
            Swal.fire({
              icon: 'error',
              title: 'Error Loading Details',
              text: err.message
            });
          } else {
            alert('Error loading details: ' + err.message);
          }
        });
    });
  });

  // Log Filter Tab Switching (Successful by default)
  const logFilterBtns = document.querySelectorAll('.log-filter-btn');
  const logRows = Array.from(document.querySelectorAll('.log-row'));
  const noFilteredLogsRow = document.getElementById('noFilteredLogsRow');
  const modelLogsPagination = document.getElementById('modelLogsPagination');
  const modelLogsPerPage = 20;
  let modelLogsCurrentPage = 1;
  let modelLogsFilter = 'success';

  function renderModelLogsPagination() {
    const filteredRows = logRows.filter(row => modelLogsFilter === 'all' || row.getAttribute('data-status') === modelLogsFilter);
    const totalPages = Math.max(1, Math.ceil(filteredRows.length / modelLogsPerPage));
    modelLogsCurrentPage = Math.min(modelLogsCurrentPage, totalPages);
    const start = (modelLogsCurrentPage - 1) * modelLogsPerPage;

    logRows.forEach(row => row.classList.add('hidden'));
    filteredRows.slice(start, start + modelLogsPerPage).forEach(row => row.classList.remove('hidden'));

    if (noFilteredLogsRow) {
      if (filteredRows.length === 0) {
        noFilteredLogsRow.classList.remove('hidden');
      } else {
        noFilteredLogsRow.classList.add('hidden');
      }
    }

    logFilterBtns.forEach(btn => {
      const isSelected = btn.getAttribute('data-filter') === modelLogsFilter;
      if (isSelected) {
        btn.classList.add('bg-white', 'text-slate-900', 'shadow-xs', 'font-semibold');
        btn.classList.remove('text-slate-600');
      } else {
        btn.classList.remove('bg-white', 'text-slate-900', 'shadow-xs', 'font-semibold');
        btn.classList.add('text-slate-600');
      }
    });

    if (!modelLogsPagination) return;
    if (filteredRows.length <= modelLogsPerPage) {
      modelLogsPagination.innerHTML = '';
      return;
    }

    const from = start + 1;
    const to = Math.min(start + modelLogsPerPage, filteredRows.length);
    let paginationHtml = `<span class="text-xs text-slate-500">Showing ${from}-${to} of ${filteredRows.length} logs</span>`;
    paginationHtml += '<div class="flex items-center gap-1">';
    paginationHtml += `<button type="button" data-log-page="${modelLogsCurrentPage - 1}" class="log-page-btn px-3 py-1.5 text-xs font-medium border rounded ${modelLogsCurrentPage === 1 ? 'text-slate-400 bg-slate-100 border-slate-200 cursor-not-allowed' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}" ${modelLogsCurrentPage === 1 ? 'disabled' : ''}>Previous</button>`;

    for (let page = 1; page <= totalPages; page += 1) {
      paginationHtml += `<button type="button" data-log-page="${page}" class="log-page-btn px-3 py-1.5 text-xs font-medium border rounded ${page === modelLogsCurrentPage ? 'text-white bg-slate-900 border-slate-900' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}">${page}</button>`;
    }

    paginationHtml += `<button type="button" data-log-page="${modelLogsCurrentPage + 1}" class="log-page-btn px-3 py-1.5 text-xs font-medium border rounded ${modelLogsCurrentPage === totalPages ? 'text-slate-400 bg-slate-100 border-slate-200 cursor-not-allowed' : 'text-slate-700 bg-white border-slate-300 hover:bg-slate-50'}" ${modelLogsCurrentPage === totalPages ? 'disabled' : ''}>Next</button>`;
    paginationHtml += '</div>';
    modelLogsPagination.innerHTML = paginationHtml;

    modelLogsPagination.querySelectorAll('.log-page-btn').forEach(button => {
      button.addEventListener('click', function() {
        modelLogsCurrentPage = Number(this.getAttribute('data-log-page'));
        renderModelLogsPagination();
      });
    });

  }

  function applyLogFilter(filter) {
    modelLogsFilter = filter;
    modelLogsCurrentPage = 1;
    renderModelLogsPagination();
  }

  logFilterBtns.forEach(btn => {
    btn.addEventListener('click', function() {
      applyLogFilter(this.getAttribute('data-filter'));
    });
  });

  // Set default view to 'success'
  applyLogFilter('success');
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
