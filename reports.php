<?php
/**
 * Berichte: gruppierte Uebersicht ueber die verfuegbaren Berichte sowie
 * klassische Genealogie-Berichte (Ahnentafel, Nachkommenliste, Familienblatt,
 * Personenblatt, Orts-/Quellenverzeichnis, Inventar, Deckblatt) mit Druck-
 * und PDF-Ausgabe sowie die bisherigen Qualitaets-/Pruefberichte.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/reports_lib.php';
require_login();

$report = trim((string)($_GET['report'] ?? ''));
$catalog = report_catalog();
if ($report !== '' && report_catalog_entry($report) === null) {
    $report = '';
}
$isNewReport = in_array($report, report_new_types(), true);
$doc = $isNewReport ? report_build_document(db(), $report, $_GET) : null;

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
    'dup_names' => [
        'id'    => 'gramps_id',
        'name'  => 'nkey',
        'birth' => 'birth_date',
        'death' => 'death_date',
    ],
    'dup_exact' => [
        'id'    => 'gramps_id',
        'name'  => 'pname',
        'birth' => 'birth_date',
        'death' => 'death_date',
    ],
];
$sortMap = $reportSortMaps[$report] ?? [];
$sort    = (string)($_GET['sort'] ?? '');
$dir     = (($_GET['dir'] ?? '') === 'desc') ? 'desc' : 'asc';
if ($sort === '' || !isset($sortMap[$sort])) {
    $sort = '';
}
// ORDER BY je Bericht: alle drei Abfragen laufen immer, durften sich
// aber nicht ueber die Sortierung des jeweils anderen Berichts broken.
$orderFor = static function (string $rep, string $default) use ($reportSortMaps, $report, $sort, $dir): string {
    if ($rep !== $report || $sort === '' || !isset($reportSortMaps[$rep][$sort])) {
        return $default;
    }
    $d = $dir === 'desc' ? 'DESC' : 'ASC';
    return implode(', ', array_map(
        static fn(string $p): string => trim($p) . ' ' . $d,
        explode(',', $reportSortMaps[$rep][$sort])
    ));
};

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
$noParents = [];
if ($report === 'no_parents') {
    $noParents = db()->query(
        'SELECT p.id, p.gramps_id,
                TRIM(CONCAT_WS(" ", p.prefix, p.given_name, p.surname)) AS pname,
                p.birth_date, p.birth_place, p.death_date, p.death_place
         FROM people p
         LEFT JOIN family_children fc ON fc.child_id = p.id
         WHERE fc.child_id IS NULL
         ORDER BY ' . $orderFor('no_parents', 'p.surname, p.given_name')
    )->fetchAll();
}

// ---------- Bericht: ueber 100 Jahre alt, ohne Sterbedatum ----------
$oldNoDeath = [];
if ($report === 'old_no_death') {
    $cutOff = date('Y-m-d', strtotime('-100 years'));
    $st = db()->prepare(
        'SELECT id, gramps_id,
                TRIM(CONCAT_WS(" ", prefix, given_name, surname)) AS pname,
                birth_date, birth_place
         FROM people p
         WHERE (death_date IS NULL OR death_date = "")
           AND birth_date IS NOT NULL AND birth_date <> ""
           AND birth_date <= ?
         ORDER BY ' . $orderFor('old_no_death', 'birth_date')
    );
    $st->execute([$cutOff]);
    $oldNoDeath = $st->fetchAll();
}

// ---------- Bericht: moegliche doppelte Personen ----------
// Personen mit identischem (normalisiertem) Vor- und Nachnamen.
// Gruppen mit gleichem Geburts-/Sterbedatum gelten als "wahrscheinlich".
$dupPersons = [];
$dupGroups  = [];
if ($report === 'dup_names') {
    $dupPersons = db()->query(
        'SELECT p.id, p.gramps_id,
                TRIM(CONCAT_WS(" ", p.prefix, p.given_name, p.surname)) AS pname,
                p.birth_date, p.birth_place, p.death_date, p.death_place,
                LOWER(TRIM(CONCAT_WS(" ", COALESCE(p.given_name, ""), COALESCE(p.surname, "")))) AS nkey
         FROM people p
         JOIN (SELECT LOWER(TRIM(CONCAT_WS(" ", COALESCE(given_name, ""), COALESCE(surname, "")))) AS nk
                 FROM people
                GROUP BY nk
               HAVING COUNT(*) >= 2) d
           ON LOWER(TRIM(CONCAT_WS(" ", COALESCE(p.given_name, ""), COALESCE(p.surname, "")))) = d.nk
         ORDER BY ' . $orderFor('dup_names', 'nkey, birth_date')
    )->fetchAll();

    $dupGroups = [];
    foreach ($dupPersons as $p) {
        $dupGroups[$p['nkey']]['persons'][] = $p;
    }
    foreach ($dupGroups as &$g) {
        $births = array_values(array_filter(array_column($g['persons'], 'birth_date')));
        $deaths = array_values(array_filter(array_column($g['persons'], 'death_date')));
        // Zwei oder mehr Personen mit gleichem (nicht-leerem) Datum => wahrscheinlich
        $g['likely'] = count(array_unique($births)) < count($births)
                    || count(array_unique($deaths)) < count($deaths);
    }
    unset($g);
}

// ---------- Bericht: garantiert doppelte Personen ----------
// Strenger als dup_names: Zusaetzlich zur identischen Datenzeile (Name,
// Geschlecht, Geburts-/Sterbedatum und -orte; Gross-/Kleinschreibung und
// Leerzeichen werden ignoriert) muessen die Familienbindungen ueberein-
// stimmen: genau dieselben Eltern-Familien (family_children) UND genau
// dieselben Kinder-Familien (families als Ehemann/Ehefrau). Solche
// Treffer sind mit hoher Sicherheit dasselbe und koennen zusammen-
// gefuehrt werden.
$dupExactGroups   = [];
$dupExactDupCount = 0;
if ($report === 'dup_exact') {
    // GROUP_CONCAT ist standardmaessig auf 1024 Bytes begrenzt; die
    // Schluessel duerfen aber nicht abgeschnitten werden.
    db()->exec('SET SESSION group_concat_max_len = 1000000');

    // Daten-Schluessel. COALESCE(literal) ist wichtig: CONCAT_WS ueber-
    // springt NULL-Felder und wuerde damit die Spalten verschieben.
    $dkey = "LOWER(TRIM(CONCAT_WS('|', "
          . "COALESCE(p.prefix, ''), COALESCE(p.given_name, ''), COALESCE(p.surname, ''), p.sex, "
          . "COALESCE(p.birth_date, ''), COALESCE(TRIM(p.birth_place), ''), "
          . "COALESCE(p.death_date, ''), COALESCE(TRIM(p.death_place), ''))))";
    $persons = db()->query(
        'SELECT p.id, p.gramps_id,
                TRIM(CONCAT_WS(" ", p.prefix, p.given_name, p.surname)) AS pname,
                p.birth_date, p.birth_place, p.death_date, p.death_place,
                ' . $dkey . ' AS dkey
         FROM people p
         ORDER BY ' . $orderFor('dup_exact', 'pname, birth_date')
    )->fetchAll();

    // Familien-Bindungen gebuendelt holen (statt korrelierter Subqueries
    // pro Person) und in PHP verheiraten.
    $pmap = [];
    $q = db()->query(
        'SELECT child_id, GROUP_CONCAT(family_id ORDER BY family_id) AS fids
         FROM family_children
         GROUP BY child_id'
    )->fetchAll();
    foreach ($q as $r) {
        $pmap[(int)$r['child_id']] = (string)$r['fids'];
    }
    // UNION (nicht UNION ALL): ein Mensch kann in derselben Familie
    // beide Rollen haben - die Familien-ID soll nur einmal zaehlen.
    $cmap = [];
    $q = db()->query(
        'SELECT pid, GROUP_CONCAT(fid ORDER BY fid) AS fids
         FROM (SELECT husband_id AS pid, id AS fid FROM families WHERE husband_id IS NOT NULL
               UNION
               SELECT wife_id AS pid, id AS fid FROM families WHERE wife_id IS NOT NULL) t
         GROUP BY pid'
    )->fetchAll();
    foreach ($q as $r) {
        $cmap[(int)$r['pid']] = (string)$r['fids'];
    }

    // Gruppieren: gleiche Daten + gleiche Eltern- + gleiche Kinder-Familien.
    $tmp = [];
    foreach ($persons as $p) {
        $k = $p['dkey'] . "\x1f"
           . ($pmap[(int)$p['id']] ?? '') . "\x1f"
           . ($cmap[(int)$p['id']] ?? '');
        $tmp[$k][] = $p;
    }

    // Alle betroffenen Familien-IDs der Duplikat-Gruppen sammeln und in
    // EINER Abfrage aufloesen ( fuer die Gruppen-Ueberschrift ).
    $famIds = [];
    foreach ($tmp as $members) {
        if (count($members) < 2) {
            continue;
        }
        foreach (array_merge(
                     explode(',', $pmap[(int)$members[0]['id']] ?? ''),
                     explode(',', $cmap[(int)$members[0]['id']] ?? '')
                 ) as $fid) {
            if ($fid !== '') {
                $famIds[(int)$fid] = true;
            }
        }
    }
    $famNames = [];
    if ($famIds) {
        $in = implode(',', array_keys($famIds));
        $q  = db()->query("SELECT id, gramps_id FROM families WHERE id IN ($in)")->fetchAll();
        foreach ($q as $f) {
            $famNames[(int)$f['id']] = (string)$f['gramps_id'];
        }
    }

    foreach ($tmp as $members) {
        if (count($members) < 2) {
            continue;
        }
        $dupExactDupCount += count($members);
        $pids = array_values(array_filter(array_map('intval', explode(',', $pmap[(int)$members[0]['id']] ?? ''))));
        $cids = array_values(array_filter(array_map('intval', explode(',', $cmap[(int)$members[0]['id']] ?? ''))));
        $pTxt = [];
        foreach ($pids as $fid) {
            $pTxt[] = $famNames[$fid] ?? ('F?' . $fid);
        }
        $cTxt = [];
        foreach ($cids as $fid) {
            $cTxt[] = $famNames[$fid] ?? ('F?' . $fid);
        }
        $famText = '';
        if ($pTxt) {
            $famText .= L('reports.dup_exact_parents') . ': ' . implode(', ', $pTxt);
        }
        if ($cTxt) {
            $famText .= ($famText !== '' ? ' · ' : '')
                      . L('reports.dup_exact_children') . ': ' . implode(', ', $cTxt);
        }
        $dupExactGroups[] = ['persons' => $members, 'famText' => $famText];
    }
}

// ---------- Druckansicht und PDF-Export ----------
$isPrint = (($_GET['print'] ?? '') === '1');
$isPdf   = (($_GET['pdf'] ?? '') === '1');

if (($isPrint || $isPdf) && $doc !== null) {
    $backParams = $_GET;
    unset($backParams['print'], $backParams['pdf']);
    $backUrl = 'reports.php' . ($backParams ? '?' . http_build_query($backParams) : '');
    if ($isPdf) {
        $doc['file_key'] = $report;
        $data = report_render_pdf($doc);
        if (php_sapi_name() !== 'cli') {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="bericht-' . preg_replace('/[^a-z0-9_]/i', '', $report) . '.pdf"');
            header('Content-Length: ' . strlen($data));
        }
        echo $data;
        exit;
    }
    echo report_render_print_page($doc, $backUrl, (string)$doc['title']);
    exit;
}

if ($isPrint || $isPdf) {
    if ($report === 'dup_names') {
        $repTitle = L('reports.dup_names');
        $repDesc  = L('reports.dup_names_desc');
        $headers  = [L('col.name'), L('col.id'), L('col.birth'), L('col.death'), L('reports.dup_hint')];
        $rows = [];
        foreach ($dupGroups as $g) {
            $badge = $g['likely'] ? L('reports.dup_likely') : '';
            foreach ($g['persons'] as $p) {
                $rows[] = [
                    trim($g['persons'][0]['pname']),
                    $p['gramps_id'],
                    fmt_date($p['birth_date']),
                    fmt_date($p['death_date']),
                    $badge,
                ];
            }
        }
        $widths = [50, 20, 42, 40, 28];
    } elseif ($report === 'dup_exact') {
        $repTitle = L('reports.dup_exact');
        $repDesc  = L('reports.dup_exact_desc');
        $headers  = [L('col.name'), L('col.id'), L('col.birth'), L('col.death'), L('reports.dup_exact_families')];
        $rows = [];
        foreach ($dupExactGroups as $g) {
            foreach ($g['persons'] as $p) {
                $rows[] = [
                    trim($g['persons'][0]['pname']),
                    $p['gramps_id'],
                    fmt_date($p['birth_date']),
                    fmt_date($p['death_date']),
                    $g['famText'],
                ];
            }
        }
        $widths = [44, 18, 40, 38, 46];
    } elseif ($report === 'old_no_death') {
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

<div class="card report-hub">
    <h2 class="report-hub-title"><?= e(L('reports.title')) ?></h2>
    <p class="report-hub-intro"><?= e(L('reports.select')) ?></p>

    <h3 class="report-hub-heading"><?= e(L('reports.important_heading')) ?></h3>
    <div class="report-grid">
        <?php foreach ($catalog as $cat): ?>
            <?php foreach ($cat['reports'] as $rid => $r): ?>
                <?php if (empty($r['important'])) { continue; } ?>
                <a class="report-card" href="reports.php?report=<?= e((string)$rid) ?>">
                    <span class="report-card-icon" aria-hidden="true"><?= $r['icon'] ?></span>
                    <span class="report-card-body">
                        <span class="report-card-title"><?= e($r['label']) ?></span>
                        <span class="report-card-desc"><?= e($r['desc']) ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </div>

    <details class="report-more">
        <summary><?= e(L('reports.more_reports')) ?></summary>
        <div class="report-more-body">
            <?php foreach ($catalog as $cat): ?>
                <?php $others = array_filter($cat['reports'], static fn(array $r): bool => empty($r['important'])); ?>
                <?php if (!$others) { continue; } ?>
                <div class="report-group">
                    <h4 class="report-group-title"><?= e($cat['label']) ?></h4>
                    <div class="report-grid report-grid-small">
                        <?php foreach ($others as $rid => $r): ?>
                            <a class="report-card report-card-small" href="reports.php?report=<?= e((string)$rid) ?>">
                                <span class="report-card-icon" aria-hidden="true"><?= $r['icon'] ?></span>
                                <span class="report-card-body">
                                    <span class="report-card-title"><?= e($r['label']) ?></span>
                                    <span class="report-card-desc"><?= e($r['desc']) ?></span>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </details>
</div>

<?php if ($doc !== null): ?>
    <?php
    $qBase = $_GET;
    unset($qBase['print'], $qBase['pdf']);
    ?>
    <div class="card report-page">
        <div class="report-actions">
            <a class="btn btn-sm btn-ghost" href="reports.php">&larr; <?= e(L('reports.back_to_reports')) ?></a>
            <a class="btn btn-sm" target="_blank" rel="noopener"
               href="reports.php?<?= e(http_build_query(array_merge($qBase, ['print' => '1']))) ?>">&#128424; <?= e(L('reports.print')) ?></a>
            <a class="btn btn-sm"
               href="reports.php?<?= e(http_build_query(array_merge($qBase, ['pdf' => '1']))) ?>">&#11015; <?= e(L('reports.pdf')) ?></a>
        </div>
        <?= report_render_options_form(db(), $report, $_GET) ?>
        <div class="report-doc">
            <?= report_render_blocks_html($doc) ?>
        </div>
    </div>
<?php endif; ?>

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

<?php if ($report === 'dup_names'): ?>
    <div class="card">
        <h3 style="margin-top:0"><?= e(L('reports.dup_names')) ?></h3>
        <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('reports.dup_names_desc')) ?></p>
        <p style="margin:0 0 12px"><?= e(L('reports.dup_count', (string)count($dupGroups), (string)count($dupPersons))) ?></p>
        <p style="margin:0 0 12px">
            <a class="btn" href="<?= e($exportQs . '&print=1') ?>"><?= e(L('reports.print')) ?></a>
            <a class="btn" href="<?= e($exportQs . '&pdf=1') ?>"><?= e(L('reports.pdf')) ?></a>
        </p>

        <?php if (!$dupGroups): ?>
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
            <?php foreach ($dupGroups as $g): ?>
                <tr>
                    <td colspan="4" style="background:var(--bg-soft, #f5f5f5);font-weight:600">
                        <?= e(trim($g['persons'][0]['pname'])) ?>
                        &nbsp;·&nbsp; <?= e(L('reports.dup_persons', (string)count($g['persons']))) ?>
                        <?php if ($g['likely']): ?>
                            <span style="margin-left:8px;padding:1px 8px;border-radius:10px;background:#b60;color:#fff;font-size:11px;font-weight:600"><?= e(L('reports.dup_likely')) ?></span>
                        <?php else: ?>
                            <span style="margin-left:8px;padding:1px 8px;border-radius:10px;background:#888;color:#fff;font-size:11px;font-weight:600"><?= e(L('reports.dup_possible')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php foreach ($g['persons'] as $p): ?>
                <tr>
                    <td><?= e($p['gramps_id']) ?></td>
                    <td><a href="person.php?id=<?= (int)$p['id'] ?>"><?= e($p['pname']) ?></a></td>
                    <td><?= fmt_date($p['birth_date']) ?><?= $p['birth_place'] ? '<br><small>' . e($p['birth_place']) . '</small>' : '' ?></td>
                    <td><?= fmt_date($p['death_date']) ?><?= $p['death_place'] ? '<br><small>' . e($p['death_place']) . '</small>' : '' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($report === 'dup_exact'): ?>
    <div class="card">
        <h3 style="margin-top:0"><?= e(L('reports.dup_exact')) ?></h3>
        <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('reports.dup_exact_desc')) ?></p>
        <p style="margin:0 0 12px"><?= e(L('reports.dup_exact_count', (string)count($dupExactGroups), (string)$dupExactDupCount)) ?></p>
        <p style="margin:0 0 12px">
            <a class="btn" href="<?= e($exportQs . '&print=1') ?>"><?= e(L('reports.print')) ?></a>
            <a class="btn" href="<?= e($exportQs . '&pdf=1') ?>"><?= e(L('reports.pdf')) ?></a>
        </p>

        <?php if (!$dupExactGroups): ?>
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
            <?php foreach ($dupExactGroups as $g): ?>
                <tr>
                    <td colspan="4" style="background:var(--bg-soft, #f5f5f5);font-weight:600">
                        <?= e(trim($g['persons'][0]['pname'])) ?>
                        &nbsp;·&nbsp; <?= e(L('reports.dup_persons', (string)count($g['persons']))) ?>
                        <span style="margin-left:8px;padding:1px 8px;border-radius:10px;background:#1a7f37;color:#fff;font-size:11px;font-weight:600"><?= e(L('reports.dup_exact_badge')) ?></span>
                        <?php if ($g['famText'] !== ''): ?>
                            <br><small style="font-weight:400;color:var(--text-dim)"><?= e($g['famText']) ?></small>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php foreach ($g['persons'] as $p): ?>
                <tr>
                    <td><?= e($p['gramps_id']) ?></td>
                    <td><a href="person.php?id=<?= (int)$p['id'] ?>"><?= e($p['pname']) ?></a></td>
                    <td><?= fmt_date($p['birth_date']) ?><?= $p['birth_place'] ? '<br><small>' . e($p['birth_place']) . '</small>' : '' ?></td>
                    <td><?= fmt_date($p['death_date']) ?><?= $p['death_place'] ? '<br><small>' . e($p['death_place']) . '</small>' : '' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>