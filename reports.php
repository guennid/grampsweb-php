<?php
/**
 * Berichte: Uebersicht ueber die verfuegbaren Berichte und deren Ergebnis.
 * Aktiv: "Personen ohne Eltern", "Personen ueber 100 ohne Sterbedatum".
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();

$report = (string)($_GET['report'] ?? 'no_parents');

// Sortier-Ausdruecke je Bericht: Spaltenschluessel => ORDER BY Ausdruck
$reportSortMaps = [
    'no_parents' => [
        'id'    => 'p.gramps_id',
        'name'  => 'p.surname, p.given_name',
        'birth' => 'p.birth_date',
        'death' => 'p.death_date',
    ],
    'old_no_death' => [
        'id'    => 'gramps_id',
        'name'  => 'surname, given_name',
        'birth' => 'birth_date',
        'age'   => '(YEAR(CURDATE())-SUBSTRING(birth_date FROM 1 FOR 4))',
    ],
];
$sortMap = $reportSortMaps[$report] ?? [];
$sort    = (string)($_GET['sort'] ?? '');
$dir     = (($_GET['dir'] ?? '') === 'desc') ? 'desc' : 'asc';
if ($sort !== '' && isset($sortMap[$sort])) {
    $d       = $dir === 'desc' ? 'DESC' : 'ASC';
    $orderBy = implode(', ', array_map(
        static fn(string $p): string => trim($p) . ' ' . $d,
        explode(',', $sortMap[$sort])
    ));
} else {
    $sort    = '';
    $orderBy = ($report === 'old_no_death') ? 'birth_date' : 'p.surname, p.given_name';
}

// Sortier-Header als Link (gleiche Optik/Verhalten wie list.php)
$reportTh = static function (string $col, string $label) use ($sortMap, $sort, $dir, $report): string {
    if (!isset($sortMap[$col])) {
        return '<th>' . e($label) . '</th>';
    }
    $isActive = ($sort === $col);
    $nextDir  = ($isActive && $dir === 'asc') ? 'desc' : 'asc';
    $href     = 'reports.php?report=' . urlencode($report)
              . '&sort=' . urlencode($col) . '&dir=' . $nextDir;
    return '<th><a href="' . e($href) . '" title="' . e(L('list.sort')) . '"'
         . ' style="color:inherit;text-decoration:none;white-space:nowrap">'
         . e($label)
         . ' <span style="font-size:10px;opacity:' . ($isActive ? '1' : '0.4') . '">'
         . ($isActive ? ($dir === 'asc' ? '&#9650;' : '&#9660;') : '&#8597;')
         . '</span></a></th>';
};

// Query-String fuer Druck-/PDF-Links (erhaelt die aktuelle Sortierung)
$exportQs = 'reports.php?report=' . urlencode($report)
          . ($sort !== '' ? '&sort=' . urlencode($sort) . '&dir=' . $dir : '');

// ---------- Bericht: Personen ohne Eltern ----------
$noParents = db()->query(
    'SELECT p.id, p.gramps_id,
            TRIM(CONCAT_WS(" ", p.prefix, p.given_name, p.surname)) AS pname,
            p.birth_date, p.birth_place, p.death_date, p.death_place
     FROM people p
     LEFT JOIN family_children fc ON fc.child_id = p.id
     WHERE fc.child_id IS NULL
     ORDER BY ' . $orderBy
)->fetchAll();

// ---------- Bericht: ueber 100 Jahre alt, ohne Sterbedatum ----------
$cutOff = date('Y-m-d', strtotime('-100 years'));
$st = db()->prepare(
    'SELECT id, gramps_id,
            TRIM(CONCAT_WS(" ", prefix, given_name, surname)) AS pname,
            birth_date, birth_place
     FROM people p
     WHERE (death_date IS NULL OR death_date = "")
       AND birth_date IS NOT NULL AND birth_date <> ""
       AND birth_date <= ?
     ORDER BY ' . $orderBy
);
$st->execute([$cutOff]);
$oldNoDeath = $st->fetchAll();

// ---------- Druckansicht und PDF-Export ----------
$isPrint = (($_GET['print'] ?? '') === '1');
$isPdf   = (($_GET['pdf'] ?? '') === '1');

if ($isPrint || $isPdf) {
    if ($report === 'old_no_death') {
        $repTitle = L('reports.old_no_death');
        $repDesc  = L('reports.old_no_death_desc');
        $headers  = [L('col.id'), L('col.name'), L('col.birth'), L('reports.age')];
        $rows = [];
        foreach ($oldNoDeath as $p) {
            $rows[] = [
                $p['gramps_id'],
                $p['pname'],
                fmt_date($p['birth_date']),
                (string)((int)date('Y') - (int)substr($p['birth_date'], 0, 4)),
            ];
        }
        $widths = [22, 78, 55, 20];
    } else {
        $repTitle = L('reports.no_parents');
        $repDesc  = L('reports.no_parents_desc');
        $headers  = [L('col.id'), L('col.name'), L('col.birth'), L('col.death')];
        $rows = [];
        foreach ($noParents as $p) {
            $rows[] = [
                $p['gramps_id'],
                $p['pname'],
                fmt_date($p['birth_date']),
                fmt_date($p['death_date']),
            ];
        }
        $widths = [22, 78, 50, 40];
    }

    if ($isPdf) {
        require_once __DIR__ . '/includes/fpdf.php';
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 8, $repTitle, 0, 1);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->MultiCell(0, 5, $repDesc);
        $pdf->Ln(1);
        $pdf->Cell(0, 6, L('reports.result_count', (string)count($rows)), 0, 1);
        $pdf->Ln(3);
        $pdf->SetFillColor(230, 230, 230);
        $pdf->SetFont('Helvetica', 'B', 9);
        foreach ($headers as $i => $h) {
            $pdf->Cell($widths[$i], 7, $h, 1, 0, 'L', true);
        }
        $pdf->Ln();
        $pdf->SetFont('Helvetica', '', 9);
        foreach ($rows as $r) {
            foreach ($r as $i => $v) {
                $max = (int)floor($widths[$i] / 1.8);
                $pdf->Cell($widths[$i], 6, mb_strimwidth($v, 0, $max, '...'), 1, 0, 'L');
            }
            $pdf->Ln();
        }
        $data = $pdf->Output('bericht-' . $report . '.pdf', 'S');
        if (php_sapi_name() === 'cli') {
            file_put_contents(__DIR__ . '/_bericht_test.pdf', $data);
        } else {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="bericht-' . $report . '.pdf"');
            header('Content-Length: ' . strlen($data));
            echo $data;
        }
        exit;
    }

    // ---- Druckansicht: eigenstaendige Seite ohne Navigation ----
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<title><?= e($repTitle) ?></title>
<style>
    body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 24px; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    p.desc { color: #444; margin: 0 0 4px; }
    table { border-collapse: collapse; width: 100%; margin-top: 10px; }
    th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
    th { background: #eee; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .no-print { margin: 12px 0; }
    @media print {
        .no-print { display: none; }
        body { margin: 0; }
        a { color: #111; text-decoration: none; }
    }
</style>
</head>
<body>
<h1><?= e($repTitle) ?></h1>
<p class="desc"><?= e($repDesc) ?></p>
<p><?= e(L('reports.result_count', (string)count($rows))) ?></p>
<table>
    <thead><tr><?php foreach ($headers as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
        <tr><?php foreach ($r as $v): ?><td><?= e($v) ?></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<div class="no-print">
    <button onclick="window.print()"><?= e(L('reports.print')) ?></button>
    <a href="reports.php?report=<?= urlencode($report) ?>">&larr; <?= e(L('common.back')) ?></a>
</div>
<script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
    <?php
    exit;
}

$page_title = L('reports.title');
$active     = 'reports';
include __DIR__ . '/includes/header.php';
?>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('reports.title')) ?></h3>
    <p style="margin:0;color:var(--text-dim)"><?= e(L('reports.select')) ?></p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
        <a class="btn" href="reports.php?report=no_parents"><?= e(L('reports.no_parents')) ?></a>
        <a class="btn" href="reports.php?report=old_no_death"><?= e(L('reports.old_no_death')) ?></a>
    </div>
</div>

<?php if ($report === 'no_parents'): ?>
    <div class="card">
        <h3 style="margin-top:0"><?= e(L('reports.no_parents')) ?></h3>
        <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('reports.no_parents_desc')) ?></p>
        <p style="margin:0 0 12px"><?= e(L('reports.result_count', number_format(count($noParents), 0, ',', '.'))) ?></p>
        <p style="margin:0 0 12px">
            <a class="btn" href="<?= e($exportQs . '&print=1') ?>"><?= e(L('reports.print')) ?></a>
            <a class="btn" href="<?= e($exportQs . '&pdf=1') ?>"><?= e(L('reports.pdf')) ?></a>
        </p>

        <?php if (!$noParents): ?>
            <p style="color:var(--text-dim);margin:0"><?= e(L('list.empty')) ?></p>
        <?php else: ?>
        <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <?= $reportTh('id', L('col.id')) ?>
                    <?= $reportTh('name', L('col.name')) ?>
                    <?= $reportTh('birth', L('col.birth')) ?>
                    <?= $reportTh('death', L('col.death')) ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($noParents as $p): ?>
                <tr>
                    <td><?= e($p['gramps_id']) ?></td>
                    <td><a href="person.php?id=<?= (int)$p['id'] ?>"><?= e($p['pname']) ?></a></td>
                    <td><?= fmt_date($p['birth_date']) ?><?= $p['birth_place'] ? '<br><small>' . e($p['birth_place']) . '</small>' : '' ?></td>
                    <td><?= fmt_date($p['death_date']) ?><?= $p['death_place'] ? '<br><small>' . e($p['death_place']) . '</small>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($report === 'old_no_death'): ?>
    <div class="card">
        <h3 style="margin-top:0"><?= e(L('reports.old_no_death')) ?></h3>
        <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('reports.old_no_death_desc')) ?></p>
        <p style="margin:0 0 12px"><?= e(L('reports.result_count', number_format(count($oldNoDeath), 0, ',', '.'))) ?></p>
        <p style="margin:0 0 12px">
            <a class="btn" href="<?= e($exportQs . '&print=1') ?>"><?= e(L('reports.print')) ?></a>
            <a class="btn" href="<?= e($exportQs . '&pdf=1') ?>"><?= e(L('reports.pdf')) ?></a>
        </p>

        <?php if (!$oldNoDeath): ?>
            <p style="color:var(--text-dim);margin:0"><?= e(L('list.empty')) ?></p>
        <?php else: ?>
        <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <?= $reportTh('id', L('col.id')) ?>
                    <?= $reportTh('name', L('col.name')) ?>
                    <?= $reportTh('birth', L('col.birth')) ?>
                    <?= $reportTh('age', L('reports.age')) ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($oldNoDeath as $p): ?>
                <tr>
                    <td><?= e($p['gramps_id']) ?></td>
                    <td><a href="person.php?id=<?= (int)$p['id'] ?>"><?= e($p['pname']) ?></a></td>
                    <td><?= fmt_date($p['birth_date']) ?><?= $p['birth_place'] ? '<br><small>' . e($p['birth_place']) . '</small>' : '' ?></td>
                    <td><?= (int)date('Y') - (int)substr($p['birth_date'], 0, 4) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>