<?php

/**
 * Отпечаток кода для точки «до»: sha256 по списку «путь + sha256 файла».
 *
 *   php scripts/eval/code_fingerprint.php [файл_вывода]
 *
 * Охват: app/, config/, routes/, resources/views, database/ — без app/Services/Evaluation и без Evaluate*.php
 * (код самой оценки не входит в «проверяемый» код). Печатает итоговый хэш и пишет полный список в файл.
 */
$root = realpath(__DIR__.'/../..');
$scopes = ['app', 'config', 'routes', 'resources/views', 'database'];
$lines = [];

foreach ($scopes as $scope) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$scope, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file->isFile()) {
            continue;
        }

        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

        if (str_starts_with($relative, 'app/Services/Evaluation/') || preg_match('#^app/Console/Commands/Evaluate[^/]*\.php$#', $relative) === 1) {
            continue;
        }

        $lines[$relative] = hash_file('sha256', $file->getPathname());
    }
}

ksort($lines);
$body = '';

foreach ($lines as $path => $hash) {
    $body .= $hash.'  '.$path."\n";
}

$total = hash('sha256', $body);
$out = ($argv[1] ?? null);
$header = "# Отпечаток кода (sha256 по строкам «хэш  путь», без app/Services/Evaluation и Evaluate*.php)\n# Снят: ".date('c')."\n# Файлов: ".count($lines)."\n# TOTAL_SHA256: {$total}\n";

if ($out !== null) {
    file_put_contents($out, $header.$body);
}

echo "TOTAL_SHA256: {$total}\nФайлов: ".count($lines)."\n";
