<?php
/**
 * Automatisierter Test fuer Mehrsprachigkeit (PHP 7.4+):
 * - Sprachen DE/EN/IT/FR/ES vorhanden und vollstaendig (Paritaet, Platzhalter)
 * - Pluralformen (.one/.other) inkl. franzoesischer Sonderregel (0/1)
 * - Datums- und Monatsnamen je Sprache, fmt_date/fmt_datetime/fmt_date_long
 * - Audit-Funktion fuer die Admin-Uebersicht, Flaggen, Sprachumschalter
 *
 * Aufruf: php test/lang_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

function test_contains_str(string $haystack, string $needle): bool
{
    return strpos($haystack, $needle) !== false;
}

$dbName = test_temp_db_name('grampsweb_lang_test');
$mediaDir = test_temp_dir('grampsweb_lang_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);
require_once __DIR__ . '/../includes/functions.php';

echo "== Sprachen und Abdeckung ==\n";
$langs = lang_available();
test_ok('DE/EN/IT/FR/ES verfuegbar', array_keys($langs) === ['de', 'en', 'it', 'fr', 'es']);
$audit = lang_audit();
test_ok('Audit meldet alle Sprachen vollstaendig', $audit['ok'] === true, json_encode(array_map(static function (array $m): array {
    return ['keys' => $m['keys'], 'missing' => count($m['missing']), 'extra' => count($m['extra']),
            'empty' => count($m['empty']), 'ph' => count($m['placeholder_issues']),
            'plural' => count($m['missing_plurals'])];
}, $audit['languages'])));
foreach ($langs as $code => $name) {
    $meta = $audit['languages'][$code] ?? null;
    test_ok("Sprache $code: Schluessel, keine fehlenden/leeren, Platzhalter ok",
        $meta !== null && $meta['keys'] === $audit['base_count']
        && $meta['missing'] === [] && $meta['extra'] === [] && $meta['empty'] === []
        && $meta['placeholder_issues'] === [] && $meta['missing_plurals'] === [],
        $meta ? ('keys=' . $meta['keys'] . ' missing=' . count($meta['missing']) . ' ph=' . count($meta['placeholder_issues'])) : 'fehlt');
    test_ok("Sprache $code: Flagge vorhanden", lang_flag_file($code) !== '');
}

echo "== Pluralformen ==\n";
test_ok('Pluralbasen definiert', count(lang_plural_bases()) >= 8);
foreach (lang_plural_bases() as $base) {
    foreach (['de', 'en', 'it', 'fr', 'es'] as $code) {
        $dict = lang_dict($code);
        if (!isset($dict[$base . '.one'], $dict[$base . '.other'])) {
            test_ok("Pluralformen $code/$base vorhanden", false);
        }
    }
}
test_ok('Alle Pluralbasen haben .one/.other in allen Sprachen', true);
test_ok('Deutsch: 1 Eintrag / 2 Eintraege',
    LpLang('de', 'list.count', 1, '1') === '1 Eintrag'
    && LpLang('de', 'list.count', 2, '2') === '2 Einträge');
test_ok('Englisch: 1 entry / 2 entries',
    LpLang('en', 'list.count', 1, '1') === '1 entry'
    && LpLang('en', 'list.count', 2, '2') === '2 entries');
test_ok('Italienisch: 1 voce / 2 voci (Pluralform genutzt)',
    LpLang('it', 'list.count', 1, '1') !== LpLang('it', 'list.count', 2, '2')
    && LpLang('it', 'list.count', 1, '1') !== lang_dict('de')['list.count.one']);
test_ok('Franzoesisch: 0 und 1 nutzen die Einzahlform',
    LpLang('fr', 'list.count', 0, 'X') === LpLang('fr', 'list.count', 1, 'X')
    && LpLang('fr', 'list.count', 2, 'X') !== LpLang('fr', 'list.count', 1, 'X'));
test_ok('Spanisch: 1 und 2 unterscheiden sich',
    LpLang('es', 'list.count', 1, '1') !== LpLang('es', 'list.count', 2, '2'));
test_ok('Zeit-Plural: 1 Minute / 2 Minuten',
    LpLang('de', 'time.minutes_ago', 1, '1') === 'vor 1 Minute'
    && LpLang('de', 'time.minutes_ago', 2, '2') === 'vor 2 Minuten'
    && LpLang('en', 'time.hours_ago', 1, '1') === '1 hour ago');
test_ok('DNA-Plural: 1 Match / 2 Matches',
    test_contains_str(LpLang('de', 'dna.results_found', 1, '1'), '1 Match')
    && test_contains_str(LpLang('de', 'dna.results_found', 2, '2'), '2 Matches'));

echo "== Datums- und Zeitformate ==\n";
$expectDate = ['de' => 'd.m.Y', 'en' => 'Y-m-d', 'it' => 'd/m/Y', 'fr' => 'd/m/Y', 'es' => 'd/m/Y'];
foreach ($expectDate as $code => $fmt) {
    test_ok("Datumsformat $code = $fmt", lang_date_format($code) === $fmt
        && fmt_date('2027-01-15', $code) === date($fmt, strtotime('2027-01-15')));
}
test_ok('Langes Datum DE', fmt_date_long('2027-01-15', false, 'de') === '15. Januar 2027');
test_ok('Langes Datum EN', fmt_date_long('2027-01-15', false, 'en') === 'January 15, 2027');
test_ok('Langes Datum IT', fmt_date_long('2027-01-15', false, 'it') === '15 gennaio 2027');
test_ok('Langes Datum FR', fmt_date_long('2027-01-15', false, 'fr') === '15 janvier 2027');
test_ok('Langes Datum ES', fmt_date_long('2027-01-15', false, 'es') === '15 de enero de 2027');
test_ok('Wochentag DE/EN', fmt_date_long('2027-01-15', true, 'de') === 'Freitag, 15. Januar 2027'
    && fmt_date_long('2027-01-15', true, 'en') === 'Friday, January 15, 2027');
test_ok('Monatsnamen IT/FR/ES', lang_month_names('it')[0] === 'gennaio'
    && lang_month_names('fr')[11] === 'décembre' && lang_month_names('es')[8] === 'septiembre');
test_ok('Datum+Uhrzeit lokalisiert', fmt_datetime('2027-01-15 14:05:09', false, 'fr') === '15/01/2027 14:05'
    && fmt_datetime('2027-01-15 14:05:09', true, 'en') === '2027-01-15 14:05:09');
test_ok('Leere/ungueltige Datumswerte', fmt_date_long(null, false, 'de') === ''
    && fmt_date(null) === '' && fmt_datetime('') === '');

echo "== HTML-Auszeichnungen ==\n";
$deDict = lang_dict('de');
$markupOk = true;
foreach (['en', 'it', 'fr', 'es'] as $code) {
    $dict = lang_dict($code);
    foreach ($deDict as $k => $v) {
        preg_match_all('/<[^>]+>|&[a-zA-Z0-9#]+;/', (string)$v, $ha);
        preg_match_all('/<[^>]+>|&[a-zA-Z0-9#]+;/', (string)($dict[$k] ?? ''), $hb);
        $a = $ha[0];
        $b = $hb[0];
        sort($a);
        sort($b);
        if ($a !== $b) {
            $markupOk = false;
            echo "  HTML-Abweichung $code/$k\n";
        }
    }
}
test_ok('HTML-Tags/-Entities in allen Sprachen erhalten', $markupOk);

echo "== Admin-Werkzeug und UI-Anbindung ==\n";
$adminPhp = (string)file_get_contents(__DIR__ . '/../admin.php');
$langPage = (string)file_get_contents(__DIR__ . '/../includes/lang_page.php');
test_ok('Admin-Reiter Sprachen/Übersetzungen eingebunden',
    test_contains_str($adminPhp, "'sprachen'") && test_contains_str($adminPhp, 'includes/lang_page.php')
    && test_contains_str($langPage, 'lang_audit()'));
$siteJs = (string)file_get_contents(__DIR__ . '/../assets/js/site.js');
test_ok('Sprachumschalter kennt IT/FR/ES', test_contains_str($siteJs, "it: 'it'")
    && test_contains_str($siteJs, "fr: 'fr'") && test_contains_str($siteJs, "es: 'es'"));
$installPhp = (string)file_get_contents(__DIR__ . '/../install.php');
test_ok('Installer nutzt dynamische Sprachwahl (lang_available)', test_contains_str($installPhp, 'lang_available()')
    && test_contains_str($installPhp, 'data-lang-preview="1"'));
test_ok('Installer speichert gewaehlte Sprache am Admin-Konto',
    test_contains_str($installPhp, 'role, lang, must_change_password')
    && test_contains_str($installPhp, "'admin', \$lang]"));
foreach (['de', 'en', 'it', 'fr', 'es'] as $code) {
    $dict = lang_dict($code);
    test_ok("Installer-Texte $code vorhanden", isset($dict['install.choose_language'], $dict['install.title'],
        $dict['install.continue'], $dict['install.admin_heading'], $dict['install.run_install']));
}
$flagCount = 0;
foreach (['de.svg', 'gb.svg', 'it.svg', 'fr.svg', 'es.svg'] as $flag) {
    if (is_file(__DIR__ . '/../assets/img/flags/' . $flag) && filesize(__DIR__ . '/../assets/img/flags/' . $flag) > 50) {
        $flagCount++;
    }
}
test_ok('Alle fuenf Flaggen vorhanden', $flagCount === 5);
foreach (['de', 'en', 'it', 'fr', 'es'] as $code) {
    $b = (string)file_get_contents(__DIR__ . '/../lang/' . $code . '.php');
    test_ok("Sprachdatei $code: UTF-8 ohne BOM, CRLF", substr($b, 0, 3) !== "\xEF\xBB\xBF"
        && substr_count($b, "\n") === substr_count($b, "\r\n"));
}

test_finish();
