# Read-only Main/UAT evidence collection. No Artisan bootstrap, deployment or correction.
[CmdletBinding()]
param(
    [ValidatePattern('^[a-f0-9]{40}$')][string] $ExpectedUatCommit = '8dc2f4343ac8a9667a6ee5175924fd25d3c76044',
    [string] $EvidenceDirectory = (Join-Path $PSScriptRoot ('MRV-2026-000002-evidence-' + (Get-Date -Format 'yyyyMMdd-HHmmss')))
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$ssh = Join-Path $env:WINDIR 'System32\OpenSSH\ssh.exe'
$key = Join-Path $env:USERPROFILE '.ssh\tpz_erp_vps_2026'
foreach ($path in @($ssh, $key)) {
    if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { throw 'Existing SSH tool/key unavailable. No remote action performed.' }
}
$sql = @'
-- Read-only reconciliation for MRV-2026-000002 / TPZ-000216.
-- Run only through approved Main/UAT access after explicitly selecting the
-- intended database. This script does not correct data; store output securely.
SET TRANSACTION READ ONLY;
START TRANSACTION;

-- Header and warehouse locations.
SELECT mrr.*, platform.name AS platform_name,
       source.name AS source_warehouse_name, source.location_type AS source_location_type,
       destination.name AS destination_warehouse_name, destination.location_type AS destination_location_type
FROM marketplace_return_removals AS mrr
LEFT JOIN marketplace_platforms AS platform ON platform.id = mrr.marketplace_platform_id
LEFT JOIN warehouses AS source ON source.id = mrr.source_warehouse_id
LEFT JOIN warehouses AS destination ON destination.id = mrr.destination_warehouse_id
WHERE mrr.reference = 'MRV-2026-000002';

-- Current line fields, provenance, product detail, and physical inventory.
SELECT item.*, product.sku, product.name AS product_name, product.model,
       product.processor, product.processor_model, product.ram, product.storage, product.screen_size,
       return_item.return_quantity AS linked_return_quantity,
       src.warehouse_id AS source_warehouse_id, src.available_quantity AS source_available,
       src.reserved_quantity AS source_reserved, src.marketplace_non_sellable_quantity AS source_non_sellable,
       dst.warehouse_id AS destination_warehouse_id, dst.qc_pending_quantity AS destination_qc_pending,
       dst.available_quantity AS destination_available, dst.damaged_quantity AS destination_damaged
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN customer_return_items AS return_item ON return_item.id = item.customer_return_item_id
LEFT JOIN product_inventories AS src ON src.id = item.source_product_inventory_id
LEFT JOIN product_inventories AS dst ON dst.id = item.destination_product_inventory_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Header lifecycle and actors.
SELECT event.*, actor.name AS actor_name
FROM marketplace_return_removal_events AS event
JOIN marketplace_return_removals AS mrr ON mrr.id = event.marketplace_return_removal_id
LEFT JOIN users AS actor ON actor.id = event.actor_user_id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY event.created_at, event.id;

-- Inspections directly attached or linked through the same customer return item.
SELECT inspection.*, item.id AS removal_item_id, mrr.reference, product.sku, product.name AS product_name
FROM customer_return_inspections AS inspection
LEFT JOIN marketplace_return_removal_items AS item
  ON item.id = inspection.marketplace_return_removal_item_id
  OR item.customer_return_item_id = inspection.customer_return_item_id
LEFT JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
LEFT JOIN products AS product ON product.id = item.product_id
WHERE mrr.reference = 'MRV-2026-000002'
   OR item.id IN (SELECT target.id FROM marketplace_return_removal_items AS target
       JOIN marketplace_return_removals AS target_mrr ON target_mrr.id = target.marketplace_return_removal_id
       JOIN products AS target_product ON target_product.id = target.product_id
       WHERE target_mrr.reference = 'MRV-2026-000002' AND target_product.sku = 'TPZ-000216')
ORDER BY inspection.inspected_at, inspection.id;

-- Reconcile requested, dispatched, received, QC complete, and pending QC.
SELECT item.id, item.quantity AS requested_quantity, item.dispatched_quantity, item.received_quantity,
       COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0) AS linked_qc_completed,
       GREATEST(0, item.received_quantity - COALESCE((SELECT SUM(i.quantity) FROM customer_return_inspections AS i
         WHERE i.marketplace_return_removal_item_id = item.id
            OR (item.customer_return_item_id IS NOT NULL AND (i.customer_return_item_id = item.customer_return_item_id
              OR i.marketplace_return_removal_item_id IN (SELECT sibling.id FROM marketplace_return_removal_items AS sibling
                 WHERE sibling.customer_return_item_id = item.customer_return_item_id)))), 0)) AS pending_qc
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216';

-- Stock movements and bucket changes for target item(s).
SELECT movement.*, bucket_change.*
FROM stock_movements AS movement
JOIN marketplace_return_removal_items AS item
  ON movement.source_type = 'marketplace_return_removal_item' AND movement.source_id = item.id
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
LEFT JOIN stock_movement_bucket_changes AS bucket_change ON bucket_change.stock_movement_id = movement.id
WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
ORDER BY movement.created_at, movement.id;

-- Current allocation balances and immutable allocation events for both inventories.
SELECT balance.*, account.identity_key, account.type AS account_type, account.name AS account_name,
       inventory.product_id, inventory.warehouse_id
FROM inventory_allocation_balances AS balance
JOIN inventory_allocation_accounts AS account ON account.id = balance.account_id
JOIN product_inventories AS inventory ON inventory.id = balance.product_inventory_id
WHERE inventory.id IN (SELECT item.source_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
  UNION SELECT item.destination_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216');

SELECT allocation_event.* FROM inventory_allocation_events AS allocation_event
WHERE allocation_event.product_inventory_id IN (SELECT item.source_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216'
  UNION SELECT item.destination_product_inventory_id FROM marketplace_return_removal_items AS item
  JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
  JOIN products AS product ON product.id = item.product_id
  WHERE mrr.reference = 'MRV-2026-000002' AND product.sku = 'TPZ-000216')
ORDER BY allocation_event.created_at, allocation_event.id;

-- Other records for the SKU, useful for detecting whether the pattern recurs.
SELECT mrr.reference, mrr.status, item.id AS removal_item_id, item.quantity,
       item.dispatched_quantity, item.received_quantity, mrr.created_at, mrr.updated_at
FROM marketplace_return_removal_items AS item
JOIN marketplace_return_removals AS mrr ON mrr.id = item.marketplace_return_removal_id
JOIN products AS product ON product.id = item.product_id
WHERE product.sku = 'TPZ-000216' ORDER BY mrr.created_at, mrr.id, item.id;

-- Activity history for the target removal.
SELECT activity.* FROM activity_logs AS activity
JOIN marketplace_return_removals AS mrr
  ON (activity.subject_type = 'marketplace_return_removal' OR activity.subject_type LIKE '%MarketplaceReturnRemoval%') AND activity.subject_id = mrr.id
WHERE mrr.reference = 'MRV-2026-000002' ORDER BY activity.created_at, activity.id;

-- Full SKU ledger, including QC inspection-sourced movements and other removals.
-- These are evidence only; never infer a corrective quantity from one UI value.
SELECT movement.* FROM stock_movements AS movement
JOIN products AS product ON product.id = movement.product_id
WHERE product.sku = 'TPZ-000216' ORDER BY movement.occurred_at, movement.id;

COMMIT;
'@
$php = @'
<?php
// Read cached configuration or parse dotenv into memory. Do not boot Laravel
// providers, sessions, queues, logging, migrations or any business service.
require getcwd().'/vendor/autoload.php';
$pdo = null;
try {
    $configPath = getcwd().'/bootstrap/cache/config.php';
    if (is_file($configPath)) {
        $config = require $configPath;
        $db = $config['database']['connections'][$config['database']['default']] ?? [];
        if (($config['app']['maintenance']['driver'] ?? 'file') !== 'file') {
            throw new RuntimeException('Non-file maintenance driver requires separate read-only verification.');
        }
    } else {
        $env = Dotenv\Dotenv::createArrayBacked(getcwd())->safeLoad();
        $get = static fn ($key, $default = null) => getenv($key) !== false ? getenv($key) : ($env[$key] ?? $default);
        if ($get('APP_MAINTENANCE_DRIVER', 'file') !== 'file') { throw new RuntimeException('Maintenance verification unavailable.'); }
        $db = ['driver' => $get('DB_CONNECTION', 'mysql'), 'url' => $get('DB_URL'),
            'host' => $get('DB_HOST', '127.0.0.1'), 'port' => $get('DB_PORT', '3306'),
            'database' => $get('DB_DATABASE'), 'username' => $get('DB_USERNAME'),
            'password' => $get('DB_PASSWORD'), 'unix_socket' => $get('DB_SOCKET', ''),
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        if ($get('MYSQL_ATTR_SSL_CA')) { $db['options'][PDO::MYSQL_ATTR_SSL_CA] = $get('MYSQL_ATTR_SSL_CA'); }
    }
    $db = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($db);
    if (($db['driver'] ?? '') !== 'mysql' || ($db['database'] ?? '') !== 'tpz_erp_uat') {
        throw new RuntimeException('Unexpected database identity.');
    }
    $manager = new Illuminate\Database\Capsule\Manager;
    $manager->addConnection($db);
    $pdo = $manager->getConnection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'tpz_erp_uat') { throw new RuntimeException('Database identity mismatch.'); }
    $pdo->exec('SET SESSION MAX_EXECUTION_TIME=15000');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $identity = $pdo->query('SELECT DATABASE() AS database_name, UTC_TIMESTAMP() AS evidence_utc, @@hostname AS database_server, @@session.time_zone AS session_timezone')->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['identity' => $identity], JSON_THROW_ON_ERROR).PHP_EOL;
    $target = $pdo->query("SELECT COUNT(*) FROM marketplace_return_removal_items item JOIN marketplace_return_removals removal ON removal.id=item.marketplace_return_removal_id JOIN products product ON product.id=item.product_id WHERE removal.reference='MRV-2026-000002' AND product.sku='TPZ-000216'")->fetchColumn();
    if ((int) $target < 1) { throw new RuntimeException('Target removal/SKU not found; no conclusion is possible.'); }
    $sql = base64_decode('__SQL_BASE64__', true);
    $sql = preg_replace('/^--.*$/m', '', $sql);
    $index = 0;
    foreach (explode(';', $sql) as $query) {
        $query = trim($query);
        if ($query === '' || in_array(strtoupper($query), ['SET TRANSACTION READ ONLY', 'START TRANSACTION', 'COMMIT'], true)) { continue; }
        if (!preg_match('/^SELECT\b/i', $query) || preg_match('/\b(INTO|FOR\s+UPDATE|LOCK\s+IN|SLEEP|BENCHMARK|GET_LOCK|OUTFILE|DUMPFILE)\b/i', $query)) {
            throw new RuntimeException('Only reviewed non-locking SELECT statements are permitted.');
        }
        $statement = $pdo->query($query);
        $rows = [];
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            if (count($rows) >= 2000) { throw new RuntimeException('Evidence exceeds safe output limit; incomplete, needs targeted review.'); }
            $rows[] = $row;
        }
        echo json_encode(['query' => ++$index, 'rows' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    }
    $pdo->exec('ROLLBACK');
    $pdo = null;
    echo "DATABASE_IDENTITY=VERIFIED\nTRANSACTION=READ_ONLY_ROLLED_BACK\nDIAGNOSTIC=PASS\nHISTORICAL_6_VS_4=UNRESOLVED\n";
} catch (Throwable $e) {
    if ($pdo !== null) { try { $pdo->exec('ROLLBACK'); } catch (Throwable) {} }
    // Do not print connection strings, credentials, SQL bindings or stack traces.
    fwrite(STDERR, "DIAGNOSTIC=FAIL; no correction performed. Error class=".get_class($e)."; code=".$e->getCode().PHP_EOL);
    exit(1);
}
'@
$php = $php.Replace('__SQL_BASE64__', [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($sql)))
$source = @'
set -euo pipefail
[[ "$(hostname -s)" == srv1952424 ]]
cd /var/www/tpz-erp-uat
[[ "$(pwd -P)" == /var/www/tpz-erp-uat && ! -L /var/www/tpz-erp-uat ]]
[[ "$(git branch --show-current)" == main ]]
case "$(git remote get-url origin)" in
 https://github.com/adiljaved104-hub/tpz-erp.git|git@github.com:adiljaved104-hub/tpz-erp.git) ;;
 *) printf 'REPOSITORY_IDENTITY=FAIL\n' >&2; exit 1 ;;
esac
[[ "$(git rev-parse HEAD)" == '__EXPECTED__' ]]
[[ -z "$(git status --porcelain --untracked-files=normal)" && ! -f storage/framework/down ]]
printf 'SERVER_IDENTITY=VERIFIED\nDEPLOYED_SHA=%s\nWORKTREE_STATUS=CLEAN\nMAINTENANCE_STATUS=INACTIVE\n' "$(git rev-parse HEAD)"
printf '%s' '__PHP_BASE64__' | base64 -d | php
[[ "$(git rev-parse HEAD)" == '__EXPECTED__' ]]
[[ -z "$(git status --porcelain --untracked-files=normal)" && ! -f storage/framework/down ]]
printf 'POST_DIAGNOSTIC_IDENTITY=UNCHANGED\n'
'@
$source = $source.Replace('__EXPECTED__', $ExpectedUatCommit).Replace('__PHP_BASE64__', [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($php)))
$encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($source.Replace([string][char]13, '')))
if ($encoded.Length -gt 31000) { throw 'Diagnostic payload exceeds the guarded Windows command-line limit. No remote action performed.' }
$result = & $ssh -i $key -o BatchMode=yes -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes -o ConnectTimeout=20 -T tpzadmin@187.53.133.85 "echo $encoded | base64 -d | bash -s" 2>&1
if ($LASTEXITCODE -ne 0 -or ($result -join [Environment]::NewLine) -notmatch 'POST_DIAGNOSTIC_IDENTITY=UNCHANGED') {
    throw 'Read-only diagnostic stopped. No retry or correction performed; do not infer a 6-versus-4 resolution.'
}
if (Test-Path -LiteralPath $EvidenceDirectory) { throw 'Evidence directory already exists; no overwrite allowed.' }
$directory = New-Item -ItemType Directory -Path $EvidenceDirectory
$acl = New-Object System.Security.AccessControl.DirectorySecurity
$acl.SetAccessRuleProtection($true, $false)
$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
$rule = New-Object System.Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
$acl.AddAccessRule($rule)
Set-Acl -LiteralPath $directory.FullName -AclObject $acl
$evidence = Join-Path $directory.FullName 'read-only-evidence.txt'
[IO.File]::WriteAllText($evidence, ($result -join [Environment]::NewLine), (New-Object Text.UTF8Encoding($false)))
$hash = (Get-FileHash -LiteralPath $evidence -Algorithm SHA256).Hash
Write-Host "DIAGNOSTIC=PASS"
Write-Host "EVIDENCE=$evidence"
Write-Host "EVIDENCE_SHA256=$hash"
Write-Host 'HISTORICAL_6_VS_4=UNRESOLVED'
Write-Warning 'Private Owner diagnostic evidence. Review actual audit and ledger rows separately; this script makes no quantity correction and does not establish physical receipt.'
