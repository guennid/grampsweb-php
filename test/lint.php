<?php
/**
 * PHP-Syntaxpruefung (php -l) fuer alle Projektdateien.
 * Aufruf: php test/lint.php
 * Exit-Code 1 bei Syntaxfehlern.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI\n");
}

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Projektordner nicht gefunden.\n");
    exit(1);
}
$skipDirs = ['.git', 'vendor', 'node_modules', 'assets', 'docs', 'lang', 'sql', 'test'];
$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $file) use ($root, $skipDirs): bool {
            if (!$file->isDir()) {
                return true;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            return !in_array($rel, $skipDirs, true);
        }
    )
);
foreach ($it as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
        $files[] = $file->getPathname();
    }
}
// Testskripte selbst ebenfalls pruefen (ausser vendor)
foreach (glob(__DIR__ . '/*.php') ?: [] as $tf) {
    $files[] = $tf;
}
$files = array_values(array_unique($files));
sort($files);

$fail = 0;
foreach ($files as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    if ($code !== 0) {
        $fail++;
        echo "FAIL  " . str_replace('\\', '/', substr($file, strlen($root) + 1)) . "\n";
        foreach ($out as $line) {
            echo '      ' . $line . "\n";
        }
    }
}
echo "\nPHP-Lint: " . (count($files) - $fail) . " OK, $fail FAIL\n";
exit($fail === 0 ? 0 : 1);
