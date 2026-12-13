<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'instructor') {
    header("Location: ../auth/login.php");
    exit;
}

$instructor_id = (int)$_SESSION['user_id'];

// Handle delete action
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $del_id = (int)$_GET['delete'];
    // Verify ownership
    $chk = $pdo->prepare("SELECT id FROM exam_records WHERE id = ? AND instructor_id = ?");
    $chk->execute([$del_id, $instructor_id]);
    if ($chk->fetch()) {
        $pdo->prepare("DELETE FROM exam_records WHERE id = ?")->execute([$del_id]);
    }
    header("Location: index.php?deleted=1");
    exit;
}

// Resolve filter options and academic context for this instructor's exams.
$dimensionJoins = "
    INNER JOIN subjects s ON s.id = er.subject_id
    LEFT JOIN sections exam_sec ON exam_sec.id = er.section_id
    LEFT JOIN sections subject_sec ON subject_sec.id = s.section_id
    LEFT JOIN semesters sem ON sem.semester_id = COALESCE(s.semester_id, exam_sec.semester_id, subject_sec.semester_id)
    LEFT JOIN academic_years ay
        ON ay.id = COALESCE(s.academic_year_id, exam_sec.academic_year_id, subject_sec.academic_year_id, sem.academic_year_id)
";
$dimensionStmt = $pdo->prepare("
    SELECT er.id AS exam_id, er.title AS exam_title, er.exam_date,
           s.id AS subject_id, s.title AS subject_title,
           COALESCE(er.section_id, s.section_id) AS section_id,
           COALESCE(exam_sec.name, subject_sec.name, 'Unassigned') AS section_name,
           COALESCE(s.academic_year_id, exam_sec.academic_year_id, subject_sec.academic_year_id, sem.academic_year_id) AS academic_year_id,
           ay.name AS academic_year_name,
           COALESCE(sem.semester_name, NULLIF(s.semester, '')) AS semester_name
    FROM exam_records er
    {$dimensionJoins}
    WHERE er.instructor_id = ?
    ORDER BY er.exam_date DESC, er.id DESC
");
$dimensionStmt->execute([$instructor_id]);
$examDimensions = $dimensionStmt->fetchAll(PDO::FETCH_ASSOC);

$academicYearOptions = [];
$semesterOptions = [];
$sectionOptions = [];
$subjectOptions = [];
$examOptions = [];
foreach ($examDimensions as $dimension) {
    if ($dimension['academic_year_id'] !== null && $dimension['academic_year_name'] !== null) {
        $academicYearOptions[(int)$dimension['academic_year_id']] = $dimension['academic_year_name'];
    }
    if ($dimension['semester_name'] !== null && trim((string)$dimension['semester_name']) !== '') {
        $semesterName = trim((string)$dimension['semester_name']);
        $semesterOptions[$semesterName] = $semesterName;
    }

    $sectionKey = $dimension['section_id'] === null ? 'unassigned' : (int)$dimension['section_id'];
    $sectionLabel = $dimension['section_name'];
    if ($dimension['academic_year_name'] !== null && $dimension['section_id'] !== null) {
        $sectionLabel .= ' · ' . $dimension['academic_year_name'];
    }
    $sectionOptions[$sectionKey] = $sectionLabel;

    $subjectLabel = $dimension['subject_title'];
    if ($dimension['academic_year_name'] !== null) {
        $subjectLabel .= ' · ' . $dimension['academic_year_name'];
    }
    $subjectOptions[(int)$dimension['subject_id']] = $subjectLabel;
    $examOptions[(int)$dimension['exam_id']] = $dimension['exam_title']
        . ' · ' . $dimension['subject_title']
        . ' · ' . date('M d, Y', strtotime($dimension['exam_date']));
}
asort($academicYearOptions, SORT_NATURAL | SORT_FLAG_CASE);
asort($semesterOptions, SORT_NATURAL | SORT_FLAG_CASE);
asort($sectionOptions, SORT_NATURAL | SORT_FLAG_CASE);
asort($subjectOptions, SORT_NATURAL | SORT_FLAG_CASE);
asort($examOptions, SORT_NATURAL | SORT_FLAG_CASE);

$filterMessages = [];
$resolveIdFilter = static function ($rawValue, array $options, string $label) use (&$filterMessages): ?int {
    if (!is_scalar($rawValue)) {
        $filterMessages[] = "The selected {$label} is invalid and was cleared.";
        return null;
    }
    $rawValue = trim((string)$rawValue);
    if ($rawValue === '') {
        return null;
    }
    $value = filter_var($rawValue, FILTER_VALIDATE_INT);
    if ($value === false || $value <= 0 || !array_key_exists($value, $options)) {
        $filterMessages[] = "The selected {$label} is unavailable and was cleared.";
        return null;
    }
    return (int)$value;
};

$selectedAcademicYear = $resolveIdFilter($_GET['academic_year_id'] ?? '', $academicYearOptions, 'academic year');
$selectedSubject = $resolveIdFilter($_GET['subject_id'] ?? '', $subjectOptions, 'subject');
$selectedExam = $resolveIdFilter($_GET['exam_id'] ?? '', $examOptions, 'examination');
$selectedSection = null;
$rawSection = $_GET['section_id'] ?? '';
$requestedSection = is_scalar($rawSection) ? trim((string)$rawSection) : '';
if (!is_scalar($rawSection)) {
    $filterMessages[] = 'The selected section is invalid and was cleared.';
}
if ($requestedSection === 'unassigned' && array_key_exists('unassigned', $sectionOptions)) {
    $selectedSection = 'unassigned';
} elseif ($requestedSection !== '') {
    $selectedSection = $resolveIdFilter($requestedSection, $sectionOptions, 'section');
}

$selectedSemester = null;
$rawSemester = $_GET['semester'] ?? '';
$requestedSemester = is_scalar($rawSemester) ? trim((string)$rawSemester) : '';
if (!is_scalar($rawSemester)) {
    $filterMessages[] = 'The selected semester is invalid and was cleared.';
}
if ($requestedSemester !== '') {
    if (array_key_exists($requestedSemester, $semesterOptions)) {
        $selectedSemester = $requestedSemester;
    } else {
        $filterMessages[] = 'The selected semester is unavailable and was cleared.';
    }
}

$filterConditions = ['er.instructor_id = ?'];
$filterParams = [$instructor_id];
$academicYearExpression = 'COALESCE(s.academic_year_id, exam_sec.academic_year_id, subject_sec.academic_year_id, sem.academic_year_id)';
$semesterExpression = "COALESCE(sem.semester_name, NULLIF(s.semester, ''))";
$sectionExpression = 'COALESCE(er.section_id, s.section_id)';
if ($selectedAcademicYear !== null) {
    $filterConditions[] = $academicYearExpression . ' = ?';
    $filterParams[] = $selectedAcademicYear;
}
if ($selectedSemester !== null) {
    $filterConditions[] = 'LOWER(TRIM(' . $semesterExpression . ')) = LOWER(TRIM(?))';
    $filterParams[] = $selectedSemester;
}
if ($selectedSection === 'unassigned') {
    $filterConditions[] = $sectionExpression . ' IS NULL';
} elseif ($selectedSection !== null) {
    $filterConditions[] = $sectionExpression . ' = ?';
    $filterParams[] = $selectedSection;
}
if ($selectedSubject !== null) {
    $filterConditions[] = 's.id = ?';
    $filterParams[] = $selectedSubject;
}
if ($selectedExam !== null) {
    $filterConditions[] = 'er.id = ?';
    $filterParams[] = $selectedExam;
}
$filterSql = 'WHERE ' . implode(' AND ', $filterConditions);

$stmt = $pdo->prepare("
    SELECT er.id, er.title, er.exam_date, er.total_items,
           s.id AS subject_id, s.title AS subject_title,
           {$sectionExpression} AS resolved_section_id,
           COALESCE(exam_sec.name, subject_sec.name, 'Unassigned') AS section_name,
           COUNT(es.id) AS score_count,
           COUNT(DISTINCT es.student_id) AS student_count,
           COALESCE(SUM(es.score), 0) AS total_score,
           COALESCE(SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END), 0) AS total_possible,
           CASE
               WHEN SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) > 0
               THEN ROUND(SUM(es.score) / SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) * 100, 1)
               ELSE NULL
           END AS avg_mps
    FROM exam_records er
    {$dimensionJoins}
    LEFT JOIN exam_scores es ON es.exam_id = er.id
    {$filterSql}
    GROUP BY er.id, er.title, er.exam_date, er.total_items, s.id, s.title,
             er.section_id, s.section_id, exam_sec.name, subject_sec.name
    ORDER BY er.exam_date DESC, er.created_at DESC
");
$stmt->execute($filterParams);
$exams = $stmt->fetchAll(PDO::FETCH_ASSOC);

$subjectStmt = $pdo->prepare("
    SELECT s.id AS subject_id, s.title AS subject_title,
           COUNT(DISTINCT er.id) AS exam_count,
           COUNT(DISTINCT CASE WHEN es.id IS NOT NULL THEN er.id END) AS scored_exam_count,
           COUNT(DISTINCT es.student_id) AS student_count,
           COUNT(es.id) AS score_count,
           COALESCE(SUM(es.score), 0) AS total_score,
           COALESCE(SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END), 0) AS total_possible,
           CASE
               WHEN SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) > 0
               THEN ROUND(SUM(es.score) / SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) * 100, 1)
               ELSE NULL
           END AS avg_mps
    FROM exam_records er
    {$dimensionJoins}
    LEFT JOIN exam_scores es ON es.exam_id = er.id
    {$filterSql}
    GROUP BY s.id, s.title
    ORDER BY s.title
");
$subjectStmt->execute($filterParams);
$subjectAnalytics = $subjectStmt->fetchAll(PDO::FETCH_ASSOC);

$sectionStmt = $pdo->prepare("
    SELECT {$sectionExpression} AS section_id,
           COALESCE(exam_sec.name, subject_sec.name, 'Unassigned') AS section_name,
           COUNT(DISTINCT er.id) AS exam_count,
           COUNT(DISTINCT CASE WHEN es.id IS NOT NULL THEN er.id END) AS scored_exam_count,
           COUNT(DISTINCT es.student_id) AS student_count,
           COUNT(es.id) AS score_count,
           COALESCE(SUM(es.score), 0) AS total_score,
           COALESCE(SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END), 0) AS total_possible,
           CASE
               WHEN SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) > 0
               THEN ROUND(SUM(es.score) / SUM(CASE WHEN es.id IS NOT NULL THEN er.total_items ELSE 0 END) * 100, 1)
               ELSE NULL
           END AS avg_mps
    FROM exam_records er
    {$dimensionJoins}
    LEFT JOIN exam_scores es ON es.exam_id = er.id
    {$filterSql}
    GROUP BY {$sectionExpression}, exam_sec.name, subject_sec.name
    ORDER BY section_name
");
$sectionStmt->execute($filterParams);
$sectionAnalytics = $sectionStmt->fetchAll(PDO::FETCH_ASSOC);

$overallScore = 0;
$overallPossible = 0;
$scoredExamCount = 0;
$examChartLabels = [];
$examChartMps = [];
foreach ($exams as &$exam) {
    $exam['score_count'] = (int)$exam['score_count'];
    $exam['student_count'] = (int)$exam['student_count'];
    $exam['total_score'] = (float)$exam['total_score'];
    $exam['total_possible'] = (float)$exam['total_possible'];
    $exam['avg_mps'] = $exam['avg_mps'] !== null ? (float)$exam['avg_mps'] : null;
    $overallScore += $exam['total_score'];
    $overallPossible += $exam['total_possible'];
    if ($exam['score_count'] > 0 && $exam['avg_mps'] !== null) {
        $scoredExamCount++;
        $examChartLabels[] = $exam['title'] . ' (' . date('M d, Y', strtotime($exam['exam_date'])) . ')';
        $examChartMps[] = $exam['avg_mps'];
    }
}
unset($exam);
$overallMps = $overallPossible > 0 ? round($overallScore / $overallPossible * 100, 1) : null;

foreach ($subjectAnalytics as &$row) {
    foreach (['exam_count', 'scored_exam_count', 'student_count', 'score_count'] as $countField) {
        $row[$countField] = (int)$row[$countField];
    }
    $row['total_score'] = (float)$row['total_score'];
    $row['total_possible'] = (float)$row['total_possible'];
    $row['avg_mps'] = $row['avg_mps'] !== null ? (float)$row['avg_mps'] : null;
}
unset($row);
foreach ($sectionAnalytics as &$row) {
    foreach (['exam_count', 'scored_exam_count', 'student_count', 'score_count'] as $countField) {
        $row[$countField] = (int)$row[$countField];
    }
    $row['total_score'] = (float)$row['total_score'];
    $row['total_possible'] = (float)$row['total_possible'];
    $row['avg_mps'] = $row['avg_mps'] !== null ? (float)$row['avg_mps'] : null;
}
unset($row);
usort($subjectAnalytics, static function ($a, $b) {
    if ($a['avg_mps'] === null && $b['avg_mps'] === null) return strcasecmp($a['subject_title'], $b['subject_title']);
    if ($a['avg_mps'] === null) return 1;
    if ($b['avg_mps'] === null) return -1;
    return $b['avg_mps'] <=> $a['avg_mps'];
});
usort($sectionAnalytics, static function ($a, $b) {
    if ($a['avg_mps'] === null && $b['avg_mps'] === null) return strcasecmp($a['section_name'], $b['section_name']);
    if ($a['avg_mps'] === null) return 1;
    if ($b['avg_mps'] === null) return -1;
    return $b['avg_mps'] <=> $a['avg_mps'];
});

$subjectChartLabels = [];
$subjectChartMps = [];
foreach ($subjectAnalytics as $subject) {
    if ($subject['avg_mps'] !== null) {
        $subjectChartLabels[] = $subject['subject_title'];
        $subjectChartMps[] = $subject['avg_mps'];
    }
}

$activeFilters = [];
if ($selectedAcademicYear !== null) $activeFilters['academic_year_id'] = $selectedAcademicYear;
if ($selectedSemester !== null) $activeFilters['semester'] = $selectedSemester;
if ($selectedSection !== null) $activeFilters['section_id'] = $selectedSection;
if ($selectedSubject !== null) $activeFilters['subject_id'] = $selectedSubject;
if ($selectedExam !== null) $activeFilters['exam_id'] = $selectedExam;
$csvUrl = '?' . http_build_query(array_merge($activeFilters, ['export' => 'csv']));
$reportScopeParts = [];
if ($selectedAcademicYear !== null) $reportScopeParts[] = 'Academic Year: ' . $academicYearOptions[$selectedAcademicYear];
if ($selectedSemester !== null) $reportScopeParts[] = 'Semester: ' . $semesterOptions[$selectedSemester];
if ($selectedSection !== null) $reportScopeParts[] = 'Section: ' . $sectionOptions[$selectedSection];
if ($selectedSubject !== null) $reportScopeParts[] = 'Subject: ' . $subjectOptions[$selectedSubject];
if ($selectedExam !== null) $reportScopeParts[] = 'Examination: ' . $examOptions[$selectedExam];
$reportScope = $reportScopeParts ? implode(' · ', $reportScopeParts) : 'All examinations assigned to this instructor';

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mps-report-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $csv = fopen('php://output', 'w');
    if ($csv === false) {
        throw new RuntimeException('Unable to open the report output stream.');
    }
    $safeCsvText = static function ($value): string {
        $value = (string)$value;
        return preg_match('/^[\\t\\r\\n ]*[=+\\-@]/', $value) ? "'" . $value : $value;
    };
    $formatMps = static function ($value): string {
        return $value === null ? '' : number_format((float)$value, 1, '.', '');
    };
    fputcsv($csv, ['Report Scope', $safeCsvText($reportScope)], ',', '"', '');
    fputcsv($csv, ['Report Type', 'Name', 'Subject', 'Section', 'Examinations', 'Scored Examinations', 'Students', 'Recorded Scores', 'Total Score', 'Total Possible', 'MPS (%)'], ',', '"', '');
    foreach ($exams as $exam) {
        fputcsv($csv, [
            'Examination', $safeCsvText($exam['title']), $safeCsvText($exam['subject_title']),
            $safeCsvText($exam['section_name']), 1, $exam['score_count'] > 0 ? 1 : 0,
            $exam['student_count'], $exam['score_count'], $exam['total_score'],
            $exam['total_possible'], $formatMps($exam['avg_mps'])
        ], ',', '"', '');
    }
    foreach ($subjectAnalytics as $subject) {
        fputcsv($csv, [
            'Subject', $safeCsvText($subject['subject_title']), '', '', $subject['exam_count'],
            $subject['scored_exam_count'], $subject['student_count'], $subject['score_count'],
            $subject['total_score'], $subject['total_possible'], $formatMps($subject['avg_mps'])
        ], ',', '"', '');
    }
    foreach ($sectionAnalytics as $section) {
        fputcsv($csv, [
            'Section', $safeCsvText($section['section_name']), '', '', $section['exam_count'],
            $section['scored_exam_count'], $section['student_count'], $section['score_count'],
            $section['total_score'], $section['total_possible'], $formatMps($section['avg_mps'])
        ], ',', '"', '');
    }
    fclose($csv);
    exit;
}

$baseUrl = '..';
$pageTitle = 'Exam Records — LearnAlytics';
include '../includes/header.php';
include '../includes/sidebar.php';
?>

<style>
    :root { --pri: #1e3a8a; --sec: #2563eb; }
    body { background: #f1f5f9; }

    .page-banner {
        background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%);
        border-radius: 16px;
        padding: 1.6rem 2rem;
        color: white;
        box-shadow: 0 10px 25px rgba(37,99,235,.18);
        margin-bottom: 2rem;
    }

    .content-card {
        background: white;
        border-radius: 16px;
        border: none;
        box-shadow: 0 4px 15px rgba(0,0,0,.06);
        overflow: hidden;
    }
    .card-hdr {
        padding: 1.1rem 1.5rem;
        border-bottom: 1px solid #f1f5f9;
        display: flex; align-items: center; justify-content: space-between;
    }
    .card-hdr h5 { font-weight: 700; color: #1e3a8a; margin: 0; }

    .table-exams { font-size: .875rem; margin: 0; width: 100%; }
    .table-exams thead { background: #f8fafc; border-bottom: 2px solid #e2e8f0; }
    .table-exams th { padding: .8rem 1rem; font-weight: 700; color: #475569; text-transform: uppercase; font-size: .72rem; letter-spacing: .5px; white-space: nowrap; }
    .table-exams td { padding: .8rem 1rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; }
    .table-exams tbody tr:hover { background: #f8fafc; }

    .mps-pill {
        display: inline-block;
        font-weight: 700;
        font-size: .82rem;
        padding: .25rem .75rem;
        border-radius: 999px;
    }
    .mps-excellent { background: #dcfce7; color: #166534; }
    .mps-good      { background: #dbeafe; color: #1e40af; }
    .mps-average   { background: #fef3c7; color: #92400e; }
    .mps-critical  { background: #fee2e2; color: #991b1b; }
    .analytics-card { background: white; border-radius: 16px; box-shadow: 0 4px 15px rgba(0,0,0,.06); }
    .analytics-chart { height: 320px; }
    .analytics-stat { border: 1px solid #e2e8f0; border-radius: 12px; padding: 1rem; height: 100%; }
    .analytics-stat .value { color: #1e3a8a; font-size: 1.5rem; font-weight: 800; }
    .analytics-stat .label { color: #64748b; font-size: .72rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    @media print {
        .no-print, nav.navbar, #sidebar { display: none !important; }
        body { background: white !important; }
        .analytics-card, .content-card { box-shadow: none !important; }
    }
</style>

<main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 pt-4" style="min-height:100vh;">

    <!-- Banner -->
    <div class="page-banner">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <span class="badge bg-white text-primary fw-bold px-3 py-1 mb-2 rounded-pill" style="font-size:.75rem;">Assessment Management</span>
                <h2 class="fw-bold mb-1"><i class="fas fa-clipboard-list me-2"></i>Exam Records</h2>
                <p class="mb-0 text-white-50 small">Manage exam scores and review filtered MPS analytics for examinations, subjects, and sections.</p>
            </div>
            <a href="create.php" class="btn btn-light fw-bold px-4 py-2 rounded-pill text-primary shadow-sm no-print">
                <i class="fas fa-plus-circle me-2"></i>New Exam Record
            </a>
        </div>
    </div>

    <?php if (isset($_GET['deleted'])): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-3 mb-4" role="alert">
            <i class="fas fa-check-circle me-2"></i>Exam record deleted successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-3 mb-4" role="alert">
            <i class="fas fa-check-circle me-2"></i>Exam scores saved successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php foreach (array_unique($filterMessages) as $filterMessage): ?>
        <div class="alert alert-warning py-2" role="status"><?php echo htmlspecialchars($filterMessage); ?></div>
    <?php endforeach; ?>

    <section class="analytics-card p-3 p-lg-4 mb-4 no-print" aria-labelledby="mpsFiltersHeading">
        <div class="mb-3">
            <h4 class="fw-bold mb-1" id="mpsFiltersHeading" style="color:#1e3a8a;">MPS Report Filters</h4>
            <p class="text-muted small mb-0">Filter dashboard metrics and detailed reports by academic year, semester, section, subject, or examination.</p>
        </div>
        <form method="get" action="index.php">
            <div class="row g-3">
                <div class="col-sm-6 col-xl">
                    <label class="form-label small fw-semibold" for="filterAcademicYear">Academic Year</label>
                    <select class="form-select" name="academic_year_id" id="filterAcademicYear">
                        <option value="">All academic years</option>
                        <?php foreach ($academicYearOptions as $yearId => $yearName): ?>
                            <option value="<?php echo (int)$yearId; ?>" <?php echo $selectedAcademicYear === (int)$yearId ? 'selected' : ''; ?>><?php echo htmlspecialchars($yearName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-xl">
                    <label class="form-label small fw-semibold" for="filterSemester">Semester</label>
                    <select class="form-select" name="semester" id="filterSemester">
                        <option value="">All semesters</option>
                        <?php foreach ($semesterOptions as $semesterName): ?>
                            <option value="<?php echo htmlspecialchars($semesterName); ?>" <?php echo $selectedSemester === $semesterName ? 'selected' : ''; ?>><?php echo htmlspecialchars($semesterName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-xl">
                    <label class="form-label small fw-semibold" for="filterSection">Section</label>
                    <select class="form-select" name="section_id" id="filterSection">
                        <option value="">All sections</option>
                        <?php foreach ($sectionOptions as $sectionId => $sectionName): ?>
                            <option value="<?php echo htmlspecialchars((string)$sectionId); ?>" <?php echo (string)$selectedSection === (string)$sectionId ? 'selected' : ''; ?>><?php echo htmlspecialchars($sectionName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-xl">
                    <label class="form-label small fw-semibold" for="filterSubject">Subject</label>
                    <select class="form-select" name="subject_id" id="filterSubject">
                        <option value="">All subjects</option>
                        <?php foreach ($subjectOptions as $subjectId => $subjectName): ?>
                            <option value="<?php echo (int)$subjectId; ?>" <?php echo $selectedSubject === (int)$subjectId ? 'selected' : ''; ?>><?php echo htmlspecialchars($subjectName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-xl">
                    <label class="form-label small fw-semibold" for="filterExam">Examination</label>
                    <select class="form-select" name="exam_id" id="filterExam">
                        <option value="">All examinations</option>
                        <?php foreach ($examOptions as $examId => $examName): ?>
                            <option value="<?php echo (int)$examId; ?>" <?php echo $selectedExam === (int)$examId ? 'selected' : ''; ?>><?php echo htmlspecialchars($examName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
                <a class="btn btn-outline-secondary" href="index.php">Reset</a>
                <button class="btn btn-primary" type="submit"><i class="fas fa-filter me-1"></i>Generate Report</button>
                <a class="btn btn-outline-success" href="<?php echo htmlspecialchars($csvUrl); ?>"><i class="fas fa-file-csv me-1"></i>Download CSV</a>
                <button class="btn btn-outline-primary" type="button" onclick="window.print()"><i class="fas fa-print me-1"></i>Print</button>
            </div>
        </form>
    </section>

    <section class="analytics-card p-3 p-lg-4 mb-4" aria-labelledby="mpsAnalyticsHeading">
            <div class="mb-3">
                <h4 class="fw-bold mb-1" id="mpsAnalyticsHeading" style="color:#1e3a8a;">
                    <i class="fas fa-chart-bar me-2 text-primary"></i>MPS Analytics
                </h4>
                <p class="text-muted small mb-0">MPS is calculated from total score obtained ÷ total possible score × 100 across the current report scope.</p>
                <p class="text-muted small mb-0"><strong>Report scope:</strong> <?php echo htmlspecialchars($reportScope); ?></p>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-sm-6 col-xl-4">
                    <div class="analytics-stat">
                        <div class="value"><?php echo $overallMps === null ? '—' : number_format($overallMps, 1) . '%'; ?></div>
                        <div class="label">Overall MPS</div>
                        <div class="small text-muted"><?php echo number_format($overallScore, 2); ?> / <?php echo number_format($overallPossible, 2); ?> points</div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-4">
                    <div class="analytics-stat">
                        <div class="value"><?php echo count($exams); ?></div>
                        <div class="label">Total Examinations</div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-4">
                    <div class="analytics-stat">
                        <div class="value"><?php echo count($subjectAnalytics); ?></div>
                        <div class="label">Total Subjects</div>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-12">
                    <div class="border rounded-3 p-3 h-100">
                        <h5 class="fw-bold mb-3" style="color:#1e3a8a;">MPS per Examination</h5>
                        <?php if (!empty($examChartMps)): ?>
                            <div class="analytics-chart"><canvas id="examMpsChart" aria-label="Average MPS per examination"></canvas></div>
                        <?php else: ?>
                            <p class="text-muted small mb-0">No examination scores have been recorded yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-12">
                    <div class="border rounded-3 p-3 h-100">
                        <h5 class="fw-bold mb-3" style="color:#1e3a8a;">Subject Performance</h5>
                        <?php if (!empty($subjectChartMps)): ?>
                            <div class="analytics-chart"><canvas id="subjectMpsChart" aria-label="Average MPS by subject"></canvas></div>
                        <?php else: ?>
                            <p class="text-muted small mb-0">Subject MPS will appear when scores are recorded.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-12">
                    <div class="border rounded-3 overflow-hidden">
                        <div class="px-3 py-2 border-bottom bg-light">
                            <h5 class="fw-bold mb-0" style="color:#1e3a8a;">Subject Performance Breakdown</h5>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="px-3">Subject</th>
                                        <th class="text-center">Exams (Scored / Total)</th>
                                        <th class="text-center">Recorded Scores</th>
                                        <th class="text-center">Students</th>
                                        <th class="text-center">Score Obtained / Possible</th>
                                        <th class="text-center">Subject MPS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($subjectAnalytics)): ?>
                                        <tr><td colspan="6" class="px-3 text-center text-muted">No subject results match these filters.</td></tr>
                                    <?php endif; ?>
                                    <?php foreach ($subjectAnalytics as $subject): ?>
                                        <tr>
                                            <td class="px-3 fw-semibold"><?php echo htmlspecialchars($subject['subject_title']); ?></td>
                                            <td class="text-center"><?php echo $subject['scored_exam_count']; ?> / <?php echo $subject['exam_count']; ?></td>
                                            <td class="text-center"><?php echo $subject['score_count']; ?></td>
                                            <td class="text-center"><?php echo $subject['student_count']; ?></td>
                                            <td class="text-center"><?php echo number_format($subject['total_score'], 2); ?> / <?php echo number_format($subject['total_possible'], 2); ?></td>
                                            <td class="text-center fw-bold"><?php echo $subject['avg_mps'] === null ? '—' : number_format($subject['avg_mps'], 1) . '%'; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
    </section>

    <!-- Exam Table -->
    <div class="content-card">
        <div class="card-hdr">
            <h5><i class="fas fa-list-alt me-2 text-primary"></i>All Recorded Exams</h5>
            <span class="badge bg-primary rounded-pill"><?php echo count($exams); ?> Exam<?php echo count($exams) !== 1 ? 's' : ''; ?></span>
        </div>
        <div style="overflow-x:auto;">
            <?php if (empty($exams)): ?>
                <div class="text-center py-5">
                    <i class="fas fa-clipboard fa-3x text-muted mb-3 d-block"></i>
                    <?php if (!empty($activeFilters)): ?>
                        <p class="text-muted fw-semibold mb-2">No examinations match the selected filters.</p>
                        <a href="index.php" class="btn btn-outline-primary rounded-pill px-4">Reset Filters</a>
                    <?php else: ?>
                        <p class="text-muted fw-semibold mb-2">No exam records yet.</p>
                        <p class="text-muted small mb-4">Create your first exam record to start tracking student scores.</p>
                        <a href="create.php" class="btn btn-primary rounded-pill px-4">
                            <i class="fas fa-plus me-2"></i>Create Exam Record
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <table class="table-exams">
                    <thead>
                        <tr>
                            <th>Exam Title</th>
                            <th>Subject</th>
                           
                            <th>Date</th>
                            <th>Total Items</th>
                            <th>Students Recorded</th>
                            <th>Score Obtained / Possible</th>
                            <th>Average MPS</th>
                            <th class="no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($exams as $exam): ?>
                            <?php
                                $mps = (float)($exam['avg_mps'] ?? 0);
                                if ($mps >= 85) $cls = 'mps-excellent';
                                elseif ($mps >= 75) $cls = 'mps-good';
                                elseif ($mps >= 60) $cls = 'mps-average';
                                else $cls = 'mps-critical';
                            ?>
                            <tr>
                                <td class="fw-bold" style="color:#1e3a8a;"><?php echo htmlspecialchars($exam['title']); ?></td>
                                <td><?php echo htmlspecialchars($exam['subject_title']); ?></td>
                                <td class="text-muted small"><?php echo date('M d, Y', strtotime($exam['exam_date'])); ?></td>
                                <td><?php echo number_format($exam['total_items']); ?></td>
                                <td><span class="badge bg-primary rounded-pill"><?php echo $exam['student_count']; ?></span></td>
                                <td><?php echo number_format($exam['total_score'], 2); ?> / <?php echo number_format($exam['total_possible'], 2); ?></td>
                                <td>
                                    <?php if ($exam['score_count'] > 0): ?>
                                        <span class="mps-pill <?php echo $cls; ?>"><?php echo $mps; ?>%</span>
                                    <?php else: ?>
                                        <span class="text-muted small">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="no-print">
                                    <div class="d-flex gap-1">
                                        <a href="create.php?edit=<?php echo $exam['id']; ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3" title="Edit / View Scores">
                                            <i class="fas fa-edit me-1"></i>Edit
                                        </a>
                                        <a href="scores.php?exam_id=<?php echo $exam['id']; ?>" class="btn btn-sm btn-outline-secondary rounded-pill px-3" title="View Score Sheet">
                                            <i class="fas fa-table me-1"></i>Scores
                                        </a>
                                        <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2"
                                            onclick="confirmDelete(<?php echo $exam['id']; ?>, '<?php echo addslashes($exam['title']); ?>')" title="Delete">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

</main>

<!-- Delete Confirm Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-danger text-white rounded-top-4">
                <h5 class="modal-title fw-bold"><i class="fas fa-exclamation-triangle me-2"></i>Confirm Delete</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-0">Are you sure you want to delete the exam <strong id="deleteExamName"></strong>? This will permanently remove all recorded scores.</p>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary rounded-pill" data-bs-dismiss="modal">Cancel</button>
                <a id="deleteConfirmBtn" href="#" class="btn btn-danger rounded-pill px-4">Delete</a>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    function renderMpsChart(canvasId, labels, values) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return;

        canvas.parentElement.style.height = Math.min(600, Math.max(280, labels.length * 32)) + 'px';
        new Chart(canvas, {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'MPS (%)',
                    data: values,
                    backgroundColor: values.map(value => value >= 75 ? 'rgba(37, 99, 235, .8)' : 'rgba(245, 158, 11, .8)'),
                    borderRadius: 6
                }]
            },
            options: {
                indexAxis: 'y',
                maintainAspectRatio: false,
                responsive: true,
                scales: {
                    x: { beginAtZero: true, max: 100, ticks: { callback: value => value + '%' } },
                    y: { grid: { display: false } }
                },
                plugins: { legend: { display: false } }
            }
        });
    }

    renderMpsChart(
        'examMpsChart',
        <?php echo json_encode($examChartLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
        <?php echo json_encode($examChartMps); ?>
    );
    renderMpsChart(
        'subjectMpsChart',
        <?php echo json_encode($subjectChartLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
        <?php echo json_encode($subjectChartMps); ?>
    );
});

function confirmDelete(id, name) {
    document.getElementById('deleteExamName').textContent = '"' + name + '"';
    document.getElementById('deleteConfirmBtn').href = 'index.php?delete=' + id;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>
