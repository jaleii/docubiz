<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../node_permission_admin.php';

$passes = 0;
function check(bool $condition, string $label): void
{
    global $passes;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$passes;
}
function rejects(callable $operation, string $label): void
{
    try { $operation(); }
    catch (InvalidArgumentException $error) { check(true, $label); return; }
    throw new RuntimeException('FAIL: ' . $label);
}

$keys = array_keys(dbzAssignableNodes());
$common = ['dashboard', 'messages', 'calendar', 'projects', 'settings', 'polls', 'own_events', 'own_tasks'];
// Exercise every combination of the six independent grants.
for ($mask = 0; $mask < (1 << count($keys)); ++$mask) {
    $chosen = [];
    foreach ($keys as $i => $key) if ($mask & (1 << $i)) $chosen[] = $key;
    $access = new DbzAccess(42, false, $chosen);
    foreach ($common as $key) check($access->can($key), "common $key mask=$mask");
    check($access->can('inventory') === (in_array('inventory_view', $chosen, true) || in_array('inventory_manage', $chosen, true)), "inventory mask=$mask");
    foreach (['inventory_manage', 'documents', 'finances', 'staff', 'projects_manage'] as $key) {
        check($access->can($key) === in_array($key, $chosen, true), "$key mask=$mask");
    }
    check($access->can('project_download') === in_array('projects_manage', $chosen, true), "download mask=$mask");
    check(!$access->can('manage_permissions'), "no privilege escalation mask=$mask");
    check(!$access->can('unexpected_node'), "unknown node denied mask=$mask");
    check(!$access->isAdmin(), "not an administrator mask=$mask");
}
$admin = new DbzAccess(1, true, []);
foreach (array_merge($common, ['inventory', 'inventory_manage', 'documents', 'finances', 'staff', 'projects_manage', 'project_download', 'manage_permissions']) as $key) {
    check($admin->can($key), "admin $key");
}
check(!$admin->can('unknown'), 'admin unknown node denied');
check(!(new DbzAccess(42, false, ['manage_permissions']))->can('manage_permissions'), 'forged admin grant ignored');
check(dbzValidateNodes([]) === [], 'zero grants allowed');
check(dbzValidateNodes(['finances', 'documents', 'finances']) === ['documents', 'finances'], 'canonicalized grants');
rejects(fn() => dbzValidateNodes(['manage_permissions']), 'admin grant cannot be assigned');
rejects(fn() => dbzValidateNodes(['admin']), 'role cannot be assigned');
rejects(fn() => dbzValidateNodes(['unknown']), 'unrecognized node');
rejects(fn() => dbzValidateNodes([['documents']]), 'nested grant refused');
rejects(fn() => dbzValidateNodes('documents'), 'scalar refused');
rejects(fn() => dbzValidateNodes(array_fill(0, 7, 'documents')), 'oversized grants refused');
check(dbzNodeRevision(['finances', 'documents']) === dbzNodeRevision(['documents', 'finances']), 'order-independent revision');
check(dbzNodeRevision(['documents']) !== dbzNodeRevision(['documents', 'finances']), 'changed revision');
echo "PASS: $passes policy and validation checks\n";
