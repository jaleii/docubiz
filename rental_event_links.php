<?php
require_once __DIR__ . '/rental_stock.php';

/** Only the original, documented unambiguous seed matches may be auto-copied.
 * A manual legacy mapping for an unclear item must NOT seed future events.
 * Match the stable inventory import code as well as the rental catalog name.
 */
function rsClearSeedSources(): array
{
    return [
        'Tiffany Chairs' => '2026-MAR-0006',
        'Kiddie Chair' => '2026-MAR-0013',
        'Royal Divan Couch' => '2026-MAR-0021',
        'Victorian Wedding Couch (white and gold)' => '2026-MAR-0020',
        'Kiddie solo couch' => '2026-MAR-0023',
        'Long Table' => '2026-MAR-0028',
        'Table round 8 seater' => '2026-MAR-0030',
        'Table round 10 seater' => '2026-MAR-0031',
        'Cocktail table' => '2026-MAR-0033',
        'Kiddie table' => '2026-MAR-0035',
        'Coffee Percolator' => '2026-MAR-0049',
        'Chocolate fountain machine' => '2026-MAR-0045',
        'Chafing dish round' => '2026-MAR-0038',
        'Chafing dish roll-top' => '2026-MAR-0036',
        'Metal Round Backdrop' => '2026-MAR-0147',
        'Leather beige couch' => '2026-MAR-0019',
        'Red accent chair' => '2026-MAR-0015',
        'Tent 10X10ft' => '2026-MAR-0053',
        'Tent 12x12ft' => '2026-MAR-0054',
        'Tent 12x24ft' => '2026-MAR-0056',
        'Tent 16x24ft' => '2026-MAR-0057',
        'Water goblet' => '2026-MAR-0084',
    ];
}

/** Require precisely one existing legacy mapping and the original source code. */
function rsClearDefaults(array $legacy): array
{
    $grouped = []; $out = []; $seeds = rsClearSeedSources();
    foreach ($legacy as $r) $grouped[$r['rental_name']][] = $r;
    foreach ($grouped as $name => $rows) {
        if (count($rows) === 1 && isset($seeds[$name]) && $rows[0]['inventory_source'] === $seeds[$name]) {
            $out[$name] = (int) $rows[0]['inventory_id'];
        }
    }
    return $out;
}

/** Called inside the same transaction that saves the rental agreement.
 * Existing names retain all links (including intentional unlinked state).
 * Removed names lose obsolete links. Only genuinely new names get clear seeds.
 */
function rsSyncAgreementLinks($conn, int $projectId, $beforeJson, string $afterJson): void
{
    $before = rsRentalLines($beforeJson)['lines'];
    $after = rsRentalLines($afterJson);
    if ($after['invalid'] || !$after['lines']) throw new RuntimeException('Unable to synchronize invalid rental lines.');
    $names = array_keys($after['lines']);
    $marks = implode(',', array_fill(0, count($names), '?'));
    rsStatement($conn, "DELETE FROM rental_agreement_inventory_links WHERE project_id=? AND rental_name NOT IN ($marks)", 'i' . str_repeat('s', count($names)), $projectId, ...$names)->close();
    $added = array_diff_key($after['lines'], $before);
    if (!$added) return;
    $defaults = rsClearDefaults(rsRows($conn, 'SELECT l.rental_name,l.inventory_id,i.inventory_source FROM rental_inventory_links l JOIN inventory_items i ON i.id=l.inventory_id'));
    foreach ($added as $name => $_) {
        if (isset($defaults[$name])) {
            rsStatement($conn, 'INSERT INTO rental_agreement_inventory_links(project_id,rental_name,inventory_id,allocated_quantity) VALUES(?,?,?,NULL)', 'isi', $projectId, $name, $defaults[$name])->close();
        }
    }
}

/** Normalize and validate submitted event allocation rows. Zero rows means unlinked. */
function rsValidateEventSelection($mode, $rows, int $rentedQuantity, array $inventory): array
{
    if (!is_string($mode) || !in_array($mode, ['components', 'split'], true) || !is_array($rows) || count($rows) > 50) {
        throw new InvalidArgumentException('Invalid inventory selection.');
    }
    $out = []; $total = 0;
    foreach ($rows as $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Invalid inventory selection.');
        $id = filter_var($row['inventory_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !isset($inventory[$id]) || array_key_exists($id, $out)) throw new InvalidArgumentException('Select distinct existing inventory records.');
        $qty = null;
        if ($mode === 'split') {
            $qty = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $rentedQuantity]]);
            if ($qty === false) throw new InvalidArgumentException('Enter a positive quantity for each selected variant.');
            $total += $qty;
        }
        $out[$id] = $qty;
    }
    if ($out && $mode === 'split' && $total !== $rentedQuantity) {
        throw new InvalidArgumentException('Split quantities must add up to the rented quantity (' . $rentedQuantity . ').');
    }
    ksort($out, SORT_NUMERIC);
    return $out;
}

function rsEventLinkRevision(array $project, string $name, array $links): string
{
    $ordered = [];
    foreach ($links as $link) $ordered[(int) $link['inventory_id']] = $link['allocated_quantity'] === null ? null : (int) $link['allocated_quantity'];
    ksort($ordered, SORT_NUMERIC);
    return hash('sha256', json_encode([
        (int) $project['id'], $name, $project['rental_items'], $project['status'],
        $project['start_date'], $project['event_time'], $project['due_date'], $project['rental_pullout_time'], $ordered,
    ], JSON_THROW_ON_ERROR));
}
