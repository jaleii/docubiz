<?php
// Scheduled stock usage, not a physical check-out/return ledger.
require_once __DIR__ . '/rental_catalog.php';

function rsCatalogNames(): array
{
    $names = [];
    foreach (rentalCatalog() as $category => $items) {
        foreach ($items as $item) $names[$item['name']] = $category;
    }
    return $names;
}

function rsRows($conn, string $sql): array
{
    $result = $conn->query($sql);
    if (!$result) throw new RuntimeException('Rental stock query failed.');
    $rows = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
    return $rows;
}

function rsStatement($conn, string $sql, string $types = '', ...$args)
{
    $stmt = $conn->prepare($sql);
    if (!$stmt || ($types !== '' && !$stmt->bind_param($types, ...$args)) || !$stmt->execute()) {
        throw new RuntimeException('Rental inventory query failed.');
    }
    return $stmt;
}

function rsStatementRows($conn, string $sql, string $types = '', ...$args): array
{
    $stmt = rsStatement($conn, $sql, $types, ...$args);
    $result = $stmt->get_result();
    if (!$result) throw new RuntimeException('Rental inventory query result unavailable.');
    $rows = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
    $stmt->close();
    return $rows;
}

function rsNow(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')); }

function rsPeriod(array $p): ?array
{
    $zone = new DateTimeZone('Asia/Manila');
    $out = [];
    foreach ([['start_date', 'event_time'], ['due_date', 'rental_pullout_time']] as [$date, $time]) {
        $d = $p[$date] ?? ''; $t = $p[$time] ?? '';
        if (!is_string($d) || !is_string($t) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) || !preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D', $t)) return null;
        if (strlen($t) === 5) $t .= ':00';
        $v = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$d $t", $zone);
        if (!$v || $v->format('Y-m-d H:i:s') !== "$d $t") return null;
        $out[] = $v;
    }
    return $out[1] > $out[0] ? $out : null;
}

function rsEventPhase(array $project, DateTimeImmutable $now): string
{
    if (in_array($project['status'] ?? '', ['Cancelled', 'Completed'], true)) return $project['status'];
    $period = rsPeriod($project);
    if (!$period) return 'Invalid schedule';
    if ($now < $period[0]) return 'Upcoming';
    return $now >= $period[1] ? 'Past' : 'Active';
}

/** Parse saved agreement quantities, not rates, billing totals, or rental days. */
function rsRentalLines($json): array
{
    $rows = is_string($json) ? json_decode($json, true) : null;
    $catalog = rsCatalogNames();
    $lines = [];
    $invalid = !is_array($rows) || !$rows;
    if (!is_array($rows)) return ['lines' => [], 'invalid' => true];
    $bad = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['name'] ?? null) || !isset($catalog[$row['name']])) {
            $invalid = true; continue;
        }
        $name = $row['name'];
        $qty = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($qty === false || ($lines[$name] ?? 0) + $qty > 100000) {
            $invalid = true; $bad[$name] = true; continue;
        }
        $lines[$name] = ($lines[$name] ?? 0) + $qty;
    }
    foreach ($bad as $name => $_) unset($lines[$name]);
    return ['lines' => $lines, 'invalid' => $invalid];
}

/** Translate one saved rental line's event-specific links into used inventory.
 * NULL quantities mean components: each uses the actual rented quantity.
 * Explicit quantities mean alternative variants: their sum MUST match the line.
 * Reject missing, mixed, duplicated or stale split links rather than overcount.
 */
function rsUsageForLine(int $quantity, array $links, array $inventory): array
{
    if (!$links) return ['usage' => [], 'reason' => 'Unlinked'];
    $mode = null; $usage = []; $sum = 0;
    foreach ($links as $link) {
        $id = (int) ($link['inventory_id'] ?? 0);
        if (!$id || !isset($inventory[$id]) || isset($usage[$id])) {
            return ['usage' => [], 'reason' => 'Missing or duplicate inventory record'];
        }
        $allocated = $link['allocated_quantity'] ?? null;
        $currentMode = $allocated === null ? 'components' : 'split';
        if ($mode !== null && $mode !== $currentMode) return ['usage' => [], 'reason' => 'Mixed allocation modes'];
        $mode = $currentMode;
        $qty = $mode === 'components' ? $quantity : filter_var($allocated, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($qty === false) return ['usage' => [], 'reason' => 'Invalid allocated quantity'];
        $usage[$id] = $qty;
        $sum += $qty;
    }
    if ($mode === 'split' && $sum !== $quantity) return ['usage' => [], 'reason' => 'Split quantities need review'];
    return ['usage' => $usage, 'reason' => null];
}

function rsCalculate(array $inventory, array $mappings, array $agreements, DateTimeImmutable $now): array
{
    $stock = []; $links = []; $unmapped = []; $invalid = []; $issues = []; $active = 0;
    foreach ($inventory as $i) {
        $id = (int) $i['id'];
        $stock[$id] = ['total' => $i['quantity'] === null ? null : (int) $i['quantity'], 'in_use' => 0, 'available' => null, 'shortage' => 0];
    }
    // Agreement ID is part of the key. There is no global fallback.
    foreach ($mappings as $m) $links[(int) $m['project_id']][$m['rental_name']][] = $m;
    foreach ($agreements as $p) {
        if (($p['project_type'] ?? '') !== 'Rental Service Agreement' || in_array($p['status'] ?? '', ['Cancelled', 'Completed'], true)) continue;
        $id = (int) $p['id'];
        $period = rsPeriod($p);
        if (!$period) { $invalid[] = $id; continue; }
        if ($now < $period[0] || $now >= $period[1]) continue;
        ++$active;
        $parsed = rsRentalLines($p['rental_items'] ?? null);
        if ($parsed['invalid']) $invalid[] = $id;
        foreach ($parsed['lines'] as $name => $qty) {
            $result = rsUsageForLine($qty, $links[$id][$name] ?? [], $stock);
            if ($result['reason'] !== null) {
                if ($result['reason'] === 'Unlinked') $unmapped[$name] = ($unmapped[$name] ?? 0) + $qty;
                else $invalid[] = $id;
                $issues[] = ['project_id' => $id, 'project_name' => $p['project_name'] ?? ('Agreement #' . $id), 'rental_name' => $name, 'quantity' => $qty, 'reason' => $result['reason']];
                continue;
            }
            foreach ($result['usage'] as $inventoryId => $used) $stock[$inventoryId]['in_use'] += $used;
        }
    }
    foreach ($stock as &$v) {
        if ($v['total'] !== null) {
            $v['available'] = max(0, $v['total'] - $v['in_use']);
            $v['shortage'] = max(0, $v['in_use'] - $v['total']);
        }
    }
    unset($v);
    return ['stock' => $stock, 'unmapped' => $unmapped, 'issues' => $issues, 'invalid' => array_values(array_unique($invalid)), 'active' => $active, 'as_of' => $now->format('Y-m-d H:i:s'), 'partial' => (bool) ($issues || $invalid)];
}

/** Called from the inventory page and notification feed outside write transactions. */
function rsSnapshot($conn): array
{
    // Keep totals, agreements and links in the same consistent read snapshot.
    // Separate queries avoid repeating large rental JSON records for every link.
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')) throw new RuntimeException('Cannot set stock snapshot isolation.');
    if (!$conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT)) {
        throw new RuntimeException('Cannot start stock snapshot.');
    }
    try {
        $inventory = rsRows($conn, 'SELECT id,quantity FROM inventory_items');
        $projects = rsRows($conn, "SELECT id,project_name,project_type,status,start_date,due_date,event_time,rental_pullout_time,rental_items
            FROM projects WHERE project_type='Rental Service Agreement' AND status NOT IN ('Cancelled','Completed')");
        $links = rsRows($conn, "SELECT l.project_id,l.rental_name,l.inventory_id,l.allocated_quantity
            FROM rental_agreement_inventory_links l JOIN projects p ON p.id=l.project_id
            WHERE p.project_type='Rental Service Agreement' AND p.status NOT IN ('Cancelled','Completed')");
        $now = rsNow();
        if (!$conn->commit()) throw new RuntimeException('Cannot finish stock snapshot.');
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return rsCalculate($inventory, $links, $projects, $now);
}
