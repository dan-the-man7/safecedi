<?php
declare(strict_types=1);

/**
 * Generates database/engine_rules_sync.sql from the PHP rule definitions so
 * M2's `rules` table stays in sync with every rule code, weight, pattern,
 * and description the engine can emit.
 *
 * Usage:
 *   php tools/export_rules_sql.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../engine/rules.php';
require_once __DIR__ . '/../engine/link_rules.php';

use SafeCedi\LinkRules;
use SafeCedi\Rules;

function sqlString(?string $value): string
{
    if ($value === null) {
        return 'NULL';
    }
    $escaped = str_replace(
        ['\\', "'", "\0", "\n", "\r"],
        ['\\\\', "\\'", '\\0', '\\n', '\\r'],
        $value
    );
    return "'" . $escaped . "'";
}

function mapFamily(string $category): string
{
    return match ($category) {
        'language'   => 'language',
        'sender'     => 'sender',
        'link'       => 'link',
        'reputation' => 'reputation',
        default      => throw new RuntimeException("Unknown rule category '{$category}'"),
    };
}

$rows = [];
$seen = [];

foreach (Rules::starter() as $rule) {
    $code = (string) $rule['code'];
    if (isset($seen[$code])) {
        fwrite(STDERR, "Duplicate rule code: {$code}\n");
        exit(1);
    }
    $seen[$code] = true;

    $rows[] = [
        'rule_code'       => $code,
        'family'          => mapFamily((string) $rule['category']),
        'pattern'         => (string) $rule['pattern'],
        'exclude_pattern' => isset($rule['exclude']) ? (string) $rule['exclude'] : null,
        'pattern_type'    => 'regex',
        'weight'          => (float) $rule['weight'],
        'active'          => !empty($rule['active']) ? 1 : 0,
        'description'     => (string) ($rule['description'] ?? ('Language/action rule ' . $code)),
    ];
}

foreach (LinkRules::CATALOG as $code => $meta) {
    if (isset($seen[$code])) {
        fwrite(STDERR, "Duplicate rule code: {$code}\n");
        exit(1);
    }
    $seen[$code] = true;

    $rows[] = [
        'rule_code'       => $code,
        'family'          => mapFamily((string) $meta['category']),
        'pattern'         => strtolower($code),
        'exclude_pattern' => null,
        'pattern_type'    => 'flag',
        'weight'          => (float) $meta['weight'],
        'active'          => 1,
        'description'     => (string) $meta['description'],
    ];
}

// Validate against M2's schema column limits before writing SQL.
foreach ($rows as $row) {
    if (strlen($row['rule_code']) > 32) {
        fwrite(STDERR, "rule_code exceeds VARCHAR(32): {$row['rule_code']}\n");
        exit(1);
    }
    if (mb_strlen($row['pattern'], 'UTF-8') > 1000) {
        fwrite(STDERR, "pattern exceeds VARCHAR(1000): {$row['rule_code']}\n");
        exit(1);
    }
    if ($row['exclude_pattern'] !== null && mb_strlen($row['exclude_pattern'], 'UTF-8') > 1000) {
        fwrite(STDERR, "exclude_pattern exceeds VARCHAR(1000): {$row['rule_code']}\n");
        exit(1);
    }
    if (mb_strlen($row['description'], 'UTF-8') > 255) {
        fwrite(STDERR, "description exceeds VARCHAR(255): {$row['rule_code']}\n");
        exit(1);
    }
}

$sqlLines = [
    '-- SafeCedi engine -> database rule sync',
    '-- GENERATED FILE: do not edit by hand. Re-run: php tools/export_rules_sql.php',
    '-- Give this file to M2 whenever rule codes, patterns, or weights change.',
    '',
    'SET NAMES utf8mb4;',
    '',
    'INSERT INTO rules (rule_code, family, pattern, exclude_pattern, pattern_type, weight, active, description)',
    'VALUES',
];

$valueSql = [];
foreach ($rows as $r) {
    $valueSql[] = sprintf(
        '    (%s, %s, %s, %s, %s, %.2f, %d, %s)',
        sqlString($r['rule_code']),
        sqlString($r['family']),
        sqlString($r['pattern']),
        sqlString($r['exclude_pattern']),
        sqlString($r['pattern_type']),
        $r['weight'],
        $r['active'],
        sqlString($r['description'])
    );
}

$sqlLines[] = implode(",\n", $valueSql);
$sqlLines[] = 'ON DUPLICATE KEY UPDATE';
$sqlLines[] = '    family = VALUES(family),';
$sqlLines[] = '    pattern = VALUES(pattern),';
$sqlLines[] = '    exclude_pattern = VALUES(exclude_pattern),';
$sqlLines[] = '    pattern_type = VALUES(pattern_type),';
$sqlLines[] = '    weight = VALUES(weight),';
$sqlLines[] = '    active = VALUES(active),';
$sqlLines[] = '    description = VALUES(description);';
$sqlLines[] = '';

$outPath = __DIR__ . '/../database/engine_rules_sync.sql';
if (file_put_contents($outPath, implode("\n", $sqlLines)) === false) {
    fwrite(STDERR, "Failed to write {$outPath}\n");
    exit(1);
}

printf("Exported %d rules to %s\n", count($rows), realpath($outPath) ?: $outPath);
