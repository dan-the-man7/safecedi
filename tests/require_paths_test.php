<?php
declare(strict_types=1);

// Run with:  php tests/require_paths_test.php
//
// Verifies on case-insensitive filesystems (macOS) that:
// 1. Every PHP file in engine/ uses lowercase snake_case filenames.
// 2. Every __DIR__-relative require/include in engine/, tests/, and tools/
//    matches the exact case-sensitive entry on disk (Linux would fatal otherwise).

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  ok    $name\n"; }
    else       { $failed++; echo "  FAIL  $name\n"; }
}

/**
 * Check exact case-sensitive file existence inside $root using scandir(),
 * because is_file() is case-insensitive on macOS APFS.
 */
function exactPathInsideRoot(string $root, string $relFromRoot): bool
{
    $norm = str_replace('\\', '/', $relFromRoot);
    $segments = [];
    foreach (explode('/', $norm) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($segments === []) {
                return false; // escapes $root
            }
            array_pop($segments);
            continue;
        }
        $segments[] = $part;
    }
    if ($segments === []) {
        return false;
    }

    $cur = $root;
    foreach ($segments as $seg) {
        if (!is_dir($cur)) {
            return false;
        }
        $entries = scandir($cur);
        if ($entries === false || !in_array($seg, $entries, true)) {
            return false;
        }
        $cur .= '/' . $seg;
    }
    return is_file($cur);
}

$root = dirname(__DIR__);

echo "\n== Engine filenames: lowercase snake_case ==\n";
$engineEntries = scandir($root . '/engine') ?: [];
foreach ($engineEntries as $entry) {
    if (!str_ends_with($entry, '.php')) {
        continue;
    }
    check(
        "engine/$entry is lowercase snake_case",
        preg_match('/^[a-z][a-z0-9_]*\.php$/', $entry) === 1
    );
}

echo "\n== Require/include paths match exact disk case ==\n";
$dirs = ['engine', 'tests', 'tools'];
foreach ($dirs as $dir) {
    $fullDir = $root . '/' . $dir;
    if (!is_dir($fullDir)) {
        continue;
    }
    $files = scandir($fullDir) ?: [];
    foreach ($files as $file) {
        if (!str_ends_with($file, '.php')) {
            continue;
        }
        $filePath = $fullDir . '/' . $file;
        $src = file_get_contents($filePath);
        if ($src === false) {
            continue;
        }
        $pattern = '/\b(?:require|require_once|include|include_once)\s*\(?\s*__DIR__\s*\.\s*([\x27"])([^\x27"]+\.php)\1/';
        if (preg_match_all($pattern, $src, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $rel = $m[2];
                $relFromRoot = $dir . '/' . ltrim($rel, '/');
                check("$dir/$file -> $rel (exact case exists)", exactPathInsideRoot($root, $relFromRoot));
            }
        }
    }
}

echo "\nPassed: $passed   Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
