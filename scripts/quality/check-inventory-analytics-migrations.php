<?php

// Explicit B7.7-H2 approval boundary, not a generic migration exemption.
$base = $argv[1] ?? '';
if (! preg_match('/^[a-f0-9]{40}$/', $base)) {
    fwrite(STDERR, "Expected an exact verified base SHA.\n");
    exit(1);
}
exec('git diff --name-status '.escapeshellarg($base).' HEAD -- database/migrations', $lines, $status);
if ($status !== 0) {
    exit(1);
}
$expected = [];
for ($i = 1; $i <= 3; $i++) {
    $expected[] = "A\tdatabase/migrations/2026_12_08_16000{$i}_create_inventory_analytics_{$i}.php";
}
sort($lines);
sort($expected);
if ($lines !== [] && $lines !== $expected) {
    fwrite(STDERR, "Rejecting unexpected migration additions, edits, deletions or renames. Only the complete approved three-file analytics batch is allowed.\n");
    exit(1);
}
if ($lines !== []) {
    $tables = [['captures', 'products', 'warehouses', 'source_watermarks'], ['positions', 'position_values', 'transit_positions', 'transit_values'], ['accounts', 'allocations']];
    foreach ($expected as $i => $entry) {
        $file = explode("\t", $entry)[1];
        $content = file_get_contents($file);
        preg_match_all("/AnalyticsSchema::create\('([a-z_]+)'/", $content, $matches);
        if ($matches[1] !== $tables[$i] || str_contains($content, 'DB::') || str_contains($content, 'Schema::table(')) {
            fwrite(STDERR, "Invalid analytics-only migration contents.\n");
            exit(1);
        }
    }
}
echo 'INVENTORY_ANALYTICS_MIGRATION_BOUNDARY=PASS count='.count($lines).PHP_EOL;
