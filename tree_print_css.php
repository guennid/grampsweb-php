<?php
/**
 * Liefert die dynamische @page-Regel fuer die Stammbaum-Druckansicht als
 * externe CSS-Datei (CSP style-src 'self' ohne Inline-Styles).
 * Aufruf: tree_print_css.php?pw=<mm>&ph=<mm>
 */
$num = static function ($v, float $default): string {
    if (!is_numeric($v)) {
        return number_format($default, 3, '.', '');
    }
    $f = (float)$v;
    if (!is_finite($f) || $f < 20 || $f > 5000) {
        $f = $default;
    }
    return rtrim(rtrim(number_format($f, 3, '.', ''), '0'), '.');
};
$pw = $num($_GET['pw'] ?? null, 210.0);
$ph = $num($_GET['ph'] ?? null, 297.0);
header('Content-Type: text/css; charset=utf-8');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
echo "@page { size: {$pw}mm {$ph}mm; margin: 0; }\n";
