<?php
/**
 * Installationsassistent: einmal im Browser aufrufen.
 * Schritt 1: Hauptsprache wählen (Deutsch, Englisch, Italienisch, Franzoesisch,
 *            Spanisch - dynamisch aus lang_available())
 * Schritt 2: MySQL-Verbindung konfigurieren, testen und installieren
 *            (legt Datenbank + alle 60 Tabellen inkl. Modul-Migrationen an,
 *             legt das Administrator-Konto mit selbst gewaehltem
 *             Benutzernamen/Passwort und optionaler E-Mail-Adresse an -
 *             kein admin/admin, schreibt die Verbindungsdaten in config.db.php)
 *
 * WICHTIG: nach der Installation diese Datei löschen!
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/install_lib.php';
if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, max-age=0');
}
start_session();

$alreadyInstalled = false;
try {
    $alreadyInstalled = (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0;
} catch (Throwable $t) {
    $alreadyInstalled = false;
}

// Gewählte Sprache übernehmen (?l=xx bzw. verstecktes POST-Feld)
$wantLang = (string)($_GET['l'] ?? $_POST['l'] ?? '');
if ($wantLang !== '' && isset(lang_available()[$wantLang])) {
    $_SESSION['lang'] = $wantLang;
    setcookie('lang', $wantLang, time() + 60 * 60 * 24 * 365, '/', '', !empty($_SERVER['HTTPS']), true);
}
$lang = current_lang();

$step   = (string)($_GET['step'] ?? $_POST['step'] ?? 'lang');
$action = (string)($_POST['action'] ?? '');
$posted = $_SERVER['REQUEST_METHOD'] === 'POST';

// Formularwerte; Defaults aus config.php
$fHost = trim($posted ? (string)($_POST['db_host'] ?? DB_HOST) : DB_HOST);
$fPort = trim($posted ? (string)($_POST['db_port'] ?? DB_PORT) : DB_PORT);
$fName = trim($posted ? (string)($_POST['db_name'] ?? DB_NAME) : DB_NAME);
$fUser = trim($posted ? (string)($_POST['db_user'] ?? DB_USER) : DB_USER);
$fPass = $posted ? (string)($_POST['db_pass'] ?? DB_PASS) : DB_PASS;

// Administrator-Konto: Benutzername und Passwort werden bei der Installation
// selbst festgelegt (kein Standardkonto admin/admin mehr).
$adminUser  = trim($posted ? (string)($_POST['admin_username'] ?? 'admin') : 'admin');
$adminEmail = trim($posted ? (string)($_POST['admin_email'] ?? '') : '');
$adminPass  = $posted ? (string)($_POST['admin_password'] ?? '') : '';
$adminPass2 = $posted ? (string)($_POST['admin_password2'] ?? '') : '';
$pwPolicy   = password_policy_settings();
$pwRules    = password_policy_rules($pwPolicy);

/** Verbindungsdaten in config.db.php schreiben (Datei anlegen oder aktualisieren) */
function install_write_config(array $c): bool
{
    $p = __DIR__ . '/config.db.php';
    $esc = function (string $v): string {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $v);
    };
    $txt = @file_get_contents($p);
    if ($txt === false) {
        // Datei fehlt (frische Installation): vollstaendig neu anlegen
        $tpl = "<?php\n"
            . "/**\n"
            . " * Datenbank-Verbindungsdaten - von install.php geschrieben.\n"
            . " */\n"
            . "define('DB_HOST', '" . $esc($c['host']) . "');\n"
            . "define('DB_PORT', '" . $esc($c['port']) . "');\n"
            . "define('DB_NAME', '" . $esc($c['name']) . "');\n"
            . "define('DB_USER', '" . $esc($c['user']) . "');\n"
            . "define('DB_PASS', '" . $esc($c['pass']) . "');\n"
            . "define('DB_CHARSET', 'utf8mb4');\n";
        return @file_put_contents($p, $tpl) !== false;
    }
    $map = ['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASS' => 'pass'];
    $new = preg_replace_callback(
        "/define\('(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS)',\s*'[^']*'\);/",
        function ($m) use ($map, $c, $esc) {
            return "define('" . $m[1] . "', '" . $esc($c[$map[$m[1]]]) . "');";
        },
        $txt
    );
    if ($new === null || $new === $txt) {
        return false;
    }
    return @file_put_contents($p, $new) !== false;
}

$messages  = [];
$hasError  = false;
$installed = false;

if ($step === 'config' && $posted && in_array($action, ['test', 'install'], true)) {
    try {
        // Administrator-Konto pruefen (nur bei der eigentlichen Installation)
        if ($action === 'install') {
            if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $adminUser)) {
                throw new RuntimeException(L('users.err_username'));
            }
            if ($adminEmail !== '' && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException(L('users.err_email'));
            }
            if ($adminPass !== $adminPass2) {
                throw new RuntimeException(L('install.err_admin_pw_mismatch'));
            }
            $pwErrs = password_policy_errors($adminPass, $adminUser);
            if ($pwErrs !== []) {
                throw new RuntimeException(implode(' ', $pwErrs));
            }
        }
        // Verbindung mit den eingegebenen Daten aufbauen
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;charset=%s', $fHost, $fPort, DB_CHARSET),
            $fUser,
            $fPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $serverVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();

        if ($action === 'test') {
            $messages[] = e(L('install.connection_ok', $serverVersion));
        } else {
            // Datenbankname pruefen (nur sichere Bezeichner zulassen)
            if (!preg_match('/^[A-Za-z0-9_]+$/', $fName)) {
                throw new RuntimeException(L('install.db_name_invalid'));
            }
            // 1) Datenbank anlegen
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $fName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $messages[] = e(L('install.db_exists', $fName));

            // 2) Schema einspielen: sql/schema.sql (55 Basistabellen), Laufzeit-Schema
            //    (GrampsImporter::ensureSchema) sowie Modul-Migrationen fuer
            //    DNA inkl. Segmente, WebSync, Freigaben, Papierkorb, Merge,
            //    Fehlerlog, Housekeeping/Archive, Sicherheit/2FA/Sitzungen,
            //    E-Mail-Warteschlange, Aufgaben und Medien-OCR (zusammen 60
            //    Tabellen); anschliessend prueft install_apply_schema() die
            //    zentralen Tabellen, neue Spalten und people.name_key samt Index.
            $pdo->exec('USE `' . $fName . '`');
            install_apply_schema($pdo, __DIR__ . '/sql/schema.sql');
            $messages[] = e(L('install.tables_created'));

            // 3) Administrator-Konto mit den selbst gewaehlten Zugangsdaten anlegen
            //    (kein Standardkonto admin/admin mehr)
            $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'");
            if ((int)$stmt->fetchColumn() === 0) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
                $stmt->execute([$adminUser]);
                if ((int)$stmt->fetchColumn() > 0) {
                    throw new RuntimeException(L('users.err_username_taken'));
                }
                $stmt = $pdo->prepare(
                    'INSERT INTO users (username, password_hash, display_name, email, role, lang, must_change_password, password_changed_at)
                     VALUES (?, ?, ?, ?, ?, ?, 0, NOW())'
                );
                $stmt->execute([$adminUser, password_hash($adminPass, PASSWORD_DEFAULT), $adminUser,
                    $adminEmail !== '' ? $adminEmail : null, 'admin', $lang]);
                $messages[] = e(L('install.user_created', $adminUser));
            } else {
                $messages[] = e(L('install.user_exists'));
            }

            $installed = true;

            // 4) Gewählte Sprache als Website-Standardsprache uebernehmen
            try {
                setting_set('default_lang', $lang);
                $messages[] = e(L('install.lang_default_set', lang_available()[$lang]));
            } catch (Throwable $t) {
                // nicht kritisch: Installer laeuft sonst weiter
            }

            // 5) config.db.php aktualisieren, falls sich etwas geändert hat
            if ($fHost !== DB_HOST || $fPort !== (string)DB_PORT || $fName !== DB_NAME
                || $fUser !== DB_USER || $fPass !== DB_PASS) {
                $messages[] = install_write_config(
                    ['host' => $fHost, 'port' => $fPort, 'name' => $fName, 'user' => $fUser, 'pass' => $fPass]
                )
                    ? e(L('install.config_saved'))
                    : '<span class="u-color-c62828">' . e(L('install.config_not_writable')) . '</span>';
            }
        }
    } catch (Throwable $t) {
        $hasError = true;
        $messages[] = '<span class="u-color-c62828">' . e(L('install.error', $t->getMessage())) . '</span>';
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(L('install.title')) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/assets/css/utilities.css') ?>">
<script src="assets/js/site.js?v=<?= filemtime(__DIR__ . '/assets/js/site.js') ?>" defer></script>
</head>
<body class="login-body">
<div class="login-card u-text-align-left">
    <h1 class="u-text-align-center"><?= e(L('install.title')) ?></h1>

    <p class="login-hint u-margin-top-0"><?= e(L('install.hint_production')) ?></p>
    <?php if ($alreadyInstalled): ?>
        <div class="error-box u-margin-bottom-12px">&#9888; <?= e(L('install.hint_already_installed')) ?></div>
    <?php endif; ?>
    <?php if (!is_https_request()): ?>
        <div class="error-box u-margin-bottom-12px">&#128274; <?= e(L('install.hint_https')) ?></div>
    <?php endif; ?>

    <?php if ($messages): ?>
        <ul class="u-line-height-1-8">
            <?php foreach ($messages as $m): ?><li><?= $m ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($step === 'lang'): ?>
        <!-- Schritt 1: Hauptsprache wählen -->
        <form method="get" action="install.php">
            <input type="hidden" name="step" value="config">
            <div class="field">
                <?php
                // "Sprache wählen" in allen verfügbaren Sprachen anzeigen
                $chooseAll = [];
                foreach (array_keys(lang_available()) as $c) {
                    $dict = lang_dict($c);
                    $chooseAll[] = $dict['install.choose_language'] ?? L('install.choose_language');
                }
                ?>
                <label for="l"><?= e(implode(' · ', $chooseAll)) ?></label>
                <div class="u-display-flex u-align-items-center u-gap-8px">
                    <?php $curFlag = lang_flag_file($lang); ?>
                    <?php if ($curFlag !== ''): ?>
                        <img class="u-border-1px-solid-rgba-0-0-0-25 u-border-radius-2px" id="inst-flag" src="assets/img/flags/<?= e($curFlag) ?>" width="27" height="18" alt="" decoding="async"
                             data-hide-on-error="1"
                            >
                    <?php else: ?>
                        <img class="u-display-none" id="inst-flag" src="" width="27" height="18" alt="" decoding="async">
                    <?php endif; ?>
                    <select class="u-flex-1 u-padding-8px" id="l" name="l"
                            data-lang-preview="1" data-flag="inst-flag">
                        <?php foreach (lang_available() as $code => $name): ?>
                            <option value="<?= e($code) ?>"<?= $code === $lang ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn"><?= e(L('install.continue')) ?></button>
        </form>

    <?php else: ?>
        <!-- Schritt 2: MySQL-Verbindung konfigurieren -->
        <form method="post" action="install.php">
            <input type="hidden" name="step" value="config">
            <input type="hidden" name="l" value="<?= e($lang) ?>">
            <p class="login-hint"><?= e(L('install.db_config_hint')) ?></p>
            <div class="field">
                <label for="db_host"><?= e(L('install.db_host')) ?></label>
                <input type="text" id="db_host" name="db_host" required value="<?= e($fHost) ?>">
            </div>
            <div class="field">
                <label for="db_port"><?= e(L('install.db_port')) ?></label>
                <input type="text" id="db_port" name="db_port" required value="<?= e($fPort) ?>">
            </div>
            <div class="field">
                <label for="db_user"><?= e(L('install.db_user')) ?></label>
                <input type="text" id="db_user" name="db_user" required value="<?= e($fUser) ?>">
            </div>
            <div class="field">
                <label for="db_pass"><?= e(L('install.db_pass')) ?></label>
                <input type="password" id="db_pass" name="db_pass" value="<?= e($fPass) ?>">
            </div>
            <div class="field">
                <label for="db_name"><?= e(L('install.db_name')) ?></label>
                <input type="text" id="db_name" name="db_name" required value="<?= e($fName) ?>">
            </div>

            <h3 class="u-margin-18px-0-4px"><?= e(L('install.admin_heading')) ?></h3>
            <p class="login-hint u-margin-top-0"><?= e(L('install.admin_hint')) ?></p>
            <div class="field">
                <label for="admin_username"><?= e(L('install.admin_username')) ?></label>
                <input type="text" id="admin_username" name="admin_username" required autocomplete="username"
                       value="<?= e($adminUser) ?>">
            </div>
            <div class="field">
                <label for="admin_email"><?= e(L('register.email')) ?></label>
                <input type="email" id="admin_email" name="admin_email" autocomplete="email"
                       value="<?= e($adminEmail) ?>">
            </div>
            <div class="field">
                <label for="admin_password"><?= e(L('install.admin_password')) ?></label>
                <input type="password" id="admin_password" name="admin_password" required
                       minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
            </div>
            <div class="field">
                <label for="admin_password2"><?= e(L('install.admin_password2')) ?></label>
                <input type="password" id="admin_password2" name="admin_password2" required
                       minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
            </div>
            <p class="login-hint u-margin-top-0">
                <strong><?= e(L('pw.rules_heading')) ?></strong><br>
                <?= e(implode(' · ', $pwRules)) ?>
            </p>
            <div class="u-display-flex u-gap-8px u-margin-top-8px">
                <button type="submit" name="action" value="test" class="btn u-flex-1" formnovalidate>
                    <?= e(L('install.test_connection')) ?>
                </button>
                <button type="submit" name="action" value="install" class="btn u-flex-1">
                    <?= e(L('install.run_install')) ?>
                </button>
            </div>
        </form>

        <?php if ($installed && !$hasError): ?>
            <p class="u-margin-top-16px">
                <a class="btn u-display-inline-block u-width-100 u-text-align-center" href="login.php">
                    <?= e(L('install.continue_to_login')) ?>
                </a>
            </p>
            <p class="login-hint"><?= e(L('install.delete_hint')) ?></p>
        <?php endif; ?>

        <p class="login-hint">
            <a href="install.php?step=lang&l=<?= e($lang) ?>">&larr; <?= e(L('install.back')) ?> &middot; <?= e(L('install.choose_language')) ?></a>
        </p>
    <?php endif; ?>
</div>
</body>
</html>