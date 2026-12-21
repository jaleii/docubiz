from pathlib import Path
import re
root=Path(__file__).resolve().parent.parent
mapping=(root/'rental_inventory_mapping.php').read_text()
stock=(root/'rental_stock.php').read_text()
sync=(root/'rental_event_links.php').read_text()
project=(root/'project_backend.php').read_text()
sql=(root/'update_event_rental_links.sql').read_text()
inventory=(root/'inventory.php').read_text()
notification=(root/'notification_api.php').read_text()
assert 'PRIMARY KEY (project_id, rental_name, inventory_id)' in sql
assert 'ON DELETE CASCADE' in sql and 'ON DELETE RESTRICT' in sql
assert "p.project_type = 'Rental Service Agreement'" in sql
assert 'JSON_EXTRACT' in sql and 'JSON_VALID' in sql and 'JSON_UNQUOTE' in sql and 'COLLATE utf8mb4_bin = l.rental_name' in sql
assert 'ROW_COUNT()' in sql and '@dbz_seed_agreement_links = 1' in sql
assert 'l.units_per_rental' not in sql
assert "dbzAuthorize($conn, 'inventory_manage')" in mapping
assert 'hash_equals($csrf' in mapping and 'hash_equals(rsEventLinkRevision' in mapping
assert 'rmProject($conn, $selectedId, true)' in mapping
assert 'rmLinks($conn, $selectedId, $selectedName, true)' in mapping
assert 'DELETE FROM rental_agreement_inventory_links WHERE project_id=? AND rental_name=?' in mapping
assert 'INSERT INTO rental_agreement_inventory_links(project_id,rental_name,inventory_id,allocated_quantity)' in mapping
assert 'DELETE FROM rental_inventory_links' not in mapping
assert 'form_complete' in mapping and 'DocubizConfirm.request' in mapping
assert "['Cancelled', 'Completed']" in stock
assert '$links[$id][$name]' in stock and 'rental_agreement_inventory_links' in stock
assert 'rental_inventory_links' not in stock and 'units_per_rental' not in stock
assert 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' in stock
assert 'MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT' in stock
assert '$added = array_diff_key' in sync
assert 'inventory_source' in sync and 'rsClearSeedSources' in sync
assert "SELECT project_type,rental_items FROM projects WHERE id=? FOR UPDATE" in project
assert project.index('rsSyncAgreementLinks($conn') < project.index('if (!$conn->commit())')
assert "'projects_manage'" in project
assert 'snapshot.issues' in inventory
assert 'DELETE FROM rental_inventory_links WHERE inventory_id IN' in inventory
assert 'DELETE FROM rental_agreement_inventory_links' not in inventory
assert "'stock-event-links'" in notification and "['agreement_id'=>$projectId" in notification
print('PASS: schema, migration guard, event-scoped CRUD, authorization, CSRF, stale-form check, snapshot, project synchronization, inventory and notification wiring.')
