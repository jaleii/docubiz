<?php
session_start();
ob_start();
require_once __DIR__ . '/db.php';
ob_end_clean();
require_once __DIR__ . '/node_permissions.php';
$dbzAccess = dbzAuthorize($conn, 'inventory_manage');
require_once __DIR__ . '/rental_event_links.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function rmEscape($v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function rmUrl(int $id, string $name = ''): string {
    return 'rental_inventory_mapping.php?' . http_build_query(['agreement_id' => $id, 'item' => $name]);
}
function rmProject($conn, int $id, bool $lock = false): ?array {
    return rsStatementRows($conn, "SELECT id,project_name,quotation_number,project_type,status,rental_type,start_date,due_date,event_time,rental_pullout_time,rental_items FROM projects WHERE id=? AND project_type='Rental Service Agreement'" . ($lock ? ' FOR UPDATE' : ''), 'i', $id)[0] ?? null;
}
function rmLinks($conn, int $id, string $name, bool $lock = false): array {
    return rsStatementRows($conn, 'SELECT inventory_id,allocated_quantity FROM rental_agreement_inventory_links WHERE project_id=? AND rental_name=? ORDER BY inventory_id' . ($lock ? ' FOR UPDATE' : ''), 'is', $id, $name);
}
function rmProjectLabel(array $p, DateTimeImmutable $now): string {
    return ($p['quotation_number'] ?: '#' . $p['id']) . ' — ' . $p['project_name'] . ' · ' . ($p['start_date'] ?: 'No date') . ' to ' . ($p['due_date'] ?: 'No date') . ' · ' . rsEventPhase($p, $now);
}
if (empty($_SESSION['rental_event_mapping_csrf'])) $_SESSION['rental_event_mapping_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['rental_event_mapping_csrf'];
$now = rsNow();
$selectedId = filter_var($_GET['agreement_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$selectedName = is_string($_GET['item'] ?? null) ? $_GET['item'] : '';
$error = ''; $message = ''; $inventory = []; $projects = []; $project = null;
$lines = []; $selectedLinks = []; $linkStatuses = []; $parsed = ['invalid' => false]; $revision = '';
$ready = false;

try {
    $inventory = rsRows($conn, 'SELECT id,product_name,product_code,category,description,unit,quantity FROM inventory_items ORDER BY product_name,description,id');
    $lookup = [];
    foreach ($inventory as $i) $lookup[(int) $i['id']] = $i;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
            dbzReject(403, 'Invalid request token. Refresh the page.');
        }
        $selectedId = filter_var($_POST['agreement_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $selectedName = is_string($_POST['rental_name'] ?? null) ? $_POST['rental_name'] : '';
        try {
            // The explicit marker also rejects max_input_vars truncation.
            if (!$selectedId || ($_POST['form_complete'] ?? '') !== '1') throw new InvalidArgumentException('Invalid rental agreement or incomplete form.');
            if (!$conn->begin_transaction()) throw new RuntimeException('Cannot start mapping transaction.');
            try {
                $locked = rmProject($conn, $selectedId, true);
                if (!$locked) throw new InvalidArgumentException('Select an existing rental service agreement.');
                $lockedLines = rsRentalLines($locked['rental_items'])['lines'];
                if (!isset($lockedLines[$selectedName])) throw new InvalidArgumentException('The selected rental item is no longer on this agreement.');
                $current = rmLinks($conn, $selectedId, $selectedName, true);
                $version = $_POST['revision'] ?? '';
                if (!is_string($version) || !hash_equals(rsEventLinkRevision($locked, $selectedName, $current), $version)) {
                    throw new InvalidArgumentException('This agreement or its links changed in another session. Review the current selections before saving.');
                }
                $selection = rsValidateEventSelection($_POST['mode'] ?? '', $_POST['links'] ?? [], $lockedLines[$selectedName], $lookup);
                // Replace ONLY this agreement + rental line. Other events cannot be affected.
                rsStatement($conn, 'DELETE FROM rental_agreement_inventory_links WHERE project_id=? AND rental_name=?', 'is', $selectedId, $selectedName)->close();
                foreach ($selection as $inventoryId => $allocation) {
                    rsStatement($conn, 'INSERT INTO rental_agreement_inventory_links(project_id,rental_name,inventory_id,allocated_quantity) VALUES(?,?,?,?)',
                        'isii', $selectedId, $selectedName, $inventoryId, $allocation)->close();
                }
                if (!$conn->commit()) throw new RuntimeException('Cannot commit mapping changes.');
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            $_SESSION['rental_event_mapping_flash'] = ['id' => $selectedId, 'name' => $selectedName];
            header('Location: ' . rmUrl($selectedId, $selectedName), true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Event rental mapping: ' . $e->getMessage());
            $error = 'Unable to save inventory links. No changes were committed.';
        }
    }

    $projects = rsRows($conn, "SELECT id,project_name,quotation_number,project_type,status,rental_type,start_date,due_date,event_time,rental_pullout_time,rental_items FROM projects WHERE project_type='Rental Service Agreement' ORDER BY start_date DESC,id DESC");
    $priority = ['Active' => 0, 'Upcoming' => 1, 'Past' => 2, 'Completed' => 3, 'Cancelled' => 4, 'Invalid schedule' => 5];
    usort($projects, static function ($a, $b) use ($priority, $now) {
        $pa = $priority[rsEventPhase($a, $now)]; $pb = $priority[rsEventPhase($b, $now)];
        if ($pa !== $pb) return $pa <=> $pb;
        $dates = strcmp((string) $a['start_date'], (string) $b['start_date']);
        return ($pa === 1 ? $dates : -$dates) ?: ((int) $b['id'] <=> (int) $a['id']);
    });
    if ($selectedId === 0 && $projects) $selectedId = (int) $projects[0]['id'];
    foreach ($projects as $p) if ((int) $p['id'] === $selectedId) { $project = $p; break; }
    if (!$project && $selectedId && !$error) $error = 'The selected rental agreement could not be found.';
    if ($project) {
        $parsed = rsRentalLines($project['rental_items']);
        $lines = $parsed['lines'];
        $allLinks = rsStatementRows($conn, 'SELECT rental_name,inventory_id,allocated_quantity FROM rental_agreement_inventory_links WHERE project_id=? ORDER BY rental_name,inventory_id', 'i', $selectedId);
        $grouped = [];
        foreach ($allLinks as $link) $grouped[$link['rental_name']][] = $link;
        foreach ($lines as $name => $qty) {
            $linkStatuses[$name] = rsUsageForLine($qty, $grouped[$name] ?? [], $lookup)['reason'] ?? 'Linked';
        }
        if (!isset($lines[$selectedName])) {
            // Prefer an unresolved item if the user has not chosen an item.
            $selectedName = '';
            foreach ($lines as $name => $qty) {
                if ($linkStatuses[$name] !== 'Linked') { $selectedName = $name; break; }
            }
            if ($selectedName === '' && $lines) $selectedName = array_key_first($lines);
        }
        if (isset($lines[$selectedName])) {
            $selectedLinks = $grouped[$selectedName] ?? [];
            $revision = rsEventLinkRevision($project, $selectedName, $selectedLinks);
        }
    }
    if (isset($_SESSION['rental_event_mapping_flash'])) {
        $flash = $_SESSION['rental_event_mapping_flash'];
        unset($_SESSION['rental_event_mapping_flash']);
        if ($flash['id'] === $selectedId && $flash['name'] === $selectedName) $message = 'Inventory links saved for this rental agreement only.';
    }
    $ready = true;
} catch (Throwable $e) {
    error_log('Event rental editor: ' . $e->getMessage());
    $error = 'Unable to load rental inventory links. Check that the event-link SQL migration has been applied.';
}

$mode = 'components';
foreach ($selectedLinks as $link) if ($link['allocated_quantity'] !== null) { $mode = 'split'; break; }
$needsReview = $linkStatuses[$selectedName] ?? '';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>DocuBiz - Rental Inventory Links</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;background:#d5dad9;color:#202c3d;font:14px/1.6 Poppins,sans-serif}header{background:#122b49;color:white;padding:15px 24px;display:flex;justify-content:space-between;align-items:center;gap:12px}header a{color:white}main{max-width:1050px;margin:24px auto;padding:0 16px}section{background:white;padding:24px;border-radius:12px;margin:16px 0}h1,h2{font-weight:500;margin:0 0 10px}h1{font-size:26px}h2{font-size:19px}p{margin:8px 0 16px}label{display:block;font-size:13px;margin-bottom:5px}select,input,button{font:inherit;border:1px solid #d5d9de;border-radius:8px;padding:9px 12px;background:white;color:#202c3d;min-width:0}select{width:100%}button{cursor:pointer}button:disabled{opacity:.5;cursor:default}.primary{background:#72dbd9;border-color:#72dbd9;color:#122b49}.mapping-row{display:grid;grid-template-columns:minmax(0,1fr) 140px 40px;align-items:end;gap:10px;margin:12px 0}.mapping-row label{margin:0}.mapping-row input{width:100%}.actions{display:flex;justify-content:flex-end;gap:10px;margin-top:20px;flex-wrap:wrap}.load-control{display:flex;align-items:flex-end;gap:12px}.load-control>label{flex:1;margin:0}.load-control>button{white-space:nowrap}.err{color:#a52b2b}.success{color:#17604e}.muted{color:#687880;font-size:12px}.review{color:#94651d}.details{display:flex;gap:8px 24px;flex-wrap:wrap;color:#526270;margin:12px 0}.details strong{font-weight:600;color:#202c3d}.mode-group{border:0;padding:0;margin:0 0 16px;display:flex;flex-direction:column;gap:5px}.mode-group legend{font-weight:600;margin-bottom:8px}.mode-group label{display:flex;align-items:flex-start;gap:8px}.mode-group input{margin-top:4px;accent-color:#122b49}.mode-group small{display:block;color:#687880}.empty{padding:12px;border:1px dashed #d5d9de;border-radius:8px;color:#687880}.allocation-summary{margin-top:12px;font-size:13px}a{color:#122b49}@media(max-width:650px){.mapping-row{grid-template-columns:minmax(0,1fr) 94px 36px;gap:6px}section{padding:16px}.load-control{align-items:stretch;flex-direction:column}.load-control button{align-self:flex-end}header{padding:14px 16px}}
</style>
<link rel="stylesheet" href="docubiz_layout.css?v=1">
</head>
<body>
<header class="db-standalone-topbar"><strong>DocuBiz</strong><a href="inventory.php" id="backInventory">Back to Inventory</a></header>
<main>
<h1>Rental Inventory Links</h1>
<p id="rentalSelectionStatus" role="status" class="muted" hidden></p>
<?php if ($error): ?><p class="err" role="alert"><?= rmEscape($error) ?></p><?php endif; ?>
<?php if ($message): ?><p class="success" role="status"><?= rmEscape($message) ?></p><?php endif; ?>
<?php if ($ready): ?>
<section>
 <h2>Select a rental agreement</h2>
 <p>Assign the inventory records used by this event. Selections are independent of all other rental agreements.</p>
 <?php if ($projects): ?>
 <form method="get" id="agreementForm" class="load-control">
  <label for="agreement_id">Rental service agreement
   <select id="agreement_id" name="agreement_id" data-loaded-value="<?= $project ? (int) $selectedId : '' ?>" required><option value="" disabled <?= !$project ? 'selected' : '' ?>>Choose an agreement</option>
   <?php foreach ($projects as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === $selectedId ? 'selected' : '' ?>><?= rmEscape(rmProjectLabel($p, $now)) ?></option><?php endforeach; ?></select>
  </label><button type="submit">Load Event</button>
 </form>
 <?php else: ?><p class="empty">No rental service agreements yet. Create one in Projects first.</p><?php endif; ?>
</section>
<?php if ($project): ?>
<section>
 <h2><?= rmEscape($project['project_name']) ?></h2>
 <div class="details"><span><strong>Agreement:</strong> <?= rmEscape($project['quotation_number'] ?: '#' . $project['id']) ?></span><span><strong>Status:</strong> <?= rmEscape(rsEventPhase($project, $now)) ?></span><span><strong>Rental:</strong> <?= rmEscape($project['start_date'] . ' ' . $project['event_time'] . ' to ' . $project['due_date'] . ' ' . $project['rental_pullout_time']) ?></span></div>
 <?php if ($parsed['invalid']): ?><p class="review">Some saved rental items are missing or invalid. Review the rental agreement in Projects.</p><?php endif; ?>
 <?php if ($lines): ?>
 <form method="get" id="itemForm" class="load-control">
  <input type="hidden" name="agreement_id" value="<?= $selectedId ?>">
  <label for="item">Rental item
   <select id="item" name="item" data-loaded-value="<?= rmEscape($selectedName) ?>" required>
   <?php foreach ($lines as $name => $qty): ?><option value="<?= rmEscape($name) ?>" <?= $name === $selectedName ? 'selected' : '' ?>><?= rmEscape($qty . ' × ' . $name . ' — ' . $linkStatuses[$name]) ?></option><?php endforeach; ?>
   </select>
  </label><button type="submit">Load Item</button>
 </form>
 <?php else: ?><p class="empty">No valid rental items for this agreement.</p><?php endif; ?>
</section>
<?php if (isset($lines[$selectedName])): ?>
<section>
 <h2><?= rmEscape($selectedName) ?> <span class="muted">· <?= (int) $lines[$selectedName] ?> rented</span></h2>
 <p class="<?= $needsReview === 'Linked' ? 'success' : 'review' ?>"><?= rmEscape($needsReview === 'Linked' ? 'Linked for this event' : $needsReview) ?></p>
 <form method="post" id="mappingForm">
  <input type="hidden" name="csrf" value="<?= rmEscape($csrf) ?>">
  <input type="hidden" name="agreement_id" value="<?= $selectedId ?>">
  <input type="hidden" name="rental_name" value="<?= rmEscape($selectedName) ?>">
  <input type="hidden" name="revision" value="<?= rmEscape($revision) ?>">
  <fieldset class="mode-group"><legend>Inventory allocation</legend>
   <label><input type="radio" name="mode" value="components" <?= $mode === 'components' ? 'checked' : '' ?>><span>Full quantity per component <small>For matching units or a set made of multiple components. Each linked record uses the full rented quantity.</small></span></label>
   <label><input type="radio" name="mode" value="split" <?= $mode === 'split' ? 'checked' : '' ?>><span>Split quantity across variants <small>For alternative colors, sizes or stock batches. The quantities must add up to the rented quantity.</small></span></label>
  </fieldset>
  <div id="mappingRows"></div>
  <button type="button" id="addMapping">+ Add inventory record</button>
  <p class="allocation-summary" id="allocationSummary" role="status"></p>
  <p class="muted">The agreement's actual rental quantity determines usage. Prices and rental days are never deducted. Removing all records leaves this line unlinked.</p>
  <!-- Keep the marker after the dynamic rows to detect truncated form posts. -->
  <input type="hidden" name="form_complete" value="1">
  <div class="actions"><button type="button" id="discardMapping">Discard Changes</button><button type="submit" class="primary" id="saveMapping" disabled>Save Links</button></div>
 </form>
</section>
<?php endif; endif; endif; ?>
</main>
<script src="record_confirmation.js?v=<?= (int) @filemtime(__DIR__ . '/record_confirmation.js') ?>"></script>
<script>
(() => {
 const loaders=[document.getElementById('agreementForm'),document.getElementById('itemForm')].filter(Boolean);
 const selectors=loaders.map(loader=>loader.querySelector('select'));
 const editor=document.getElementById('mappingForm');
 const selectionStatus=document.getElementById('rentalSelectionStatus');
 let saving=false,switching=false;
 let editorDirty=()=>false,refreshEditor=()=>{};
 const selectionMatches=()=>selectors.every(select=>select.value===select.dataset.loadedValue);
 function restoreSelections(){selectors.forEach(select=>{select.value=select.dataset.loadedValue;});}
 function syncNavigation(){
  const busy=saving||switching;
  loaders.forEach(loader=>{loader.inert=busy;});
  if(editor){editor.inert=busy||!selectionMatches();editor.setAttribute('aria-busy',String(busy));}
  selectionStatus.hidden=!busy;
  selectionStatus.textContent=switching?'Confirm the rental selection…':saving?'Loading selected rental details…':'';
  refreshEditor();
 }
 async function allowDiscard(){
  return !editorDirty()||(window.DocubizConfirm&&await DocubizConfirm.request('Discard changes?','Unsaved inventory selections for this event will be lost.','Discard'));
 }
 function startNavigation(){saving=true;syncNavigation();}
 async function loadSelection(loader){
  if(saving||switching)return;
  if(!loader.reportValidity()){restoreSelections();syncNavigation();return;}
  // Freeze the old editor the instant a new event/item is selected.
  // The server will render the new quantity, name, links and revision together.
  switching=true;syncNavigation();
  let accepted=false;
  try{accepted=await allowDiscard();}catch(error){console.error('Unable to confirm rental selection',error);}
  switching=false;
  if(!accepted){restoreSelections();syncNavigation();return;}
  startNavigation();
  HTMLFormElement.prototype.submit.call(loader);
 }
 loaders.forEach(loader=>{
  const select=loader.querySelector('select');
  select.addEventListener('change',()=>{if(select.value!==select.dataset.loadedValue)loadSelection(loader);});
  loader.addEventListener('submit',event=>{event.preventDefault();loadSelection(loader);});
 });
 // Browser history can restore an old dropdown selection. Always use
 // the values rendered by PHP for the currently loaded editor.
 window.addEventListener('pageshow',()=>{
  saving=false;switching=false;restoreSelections();syncNavigation();
 });
 window.addEventListener('beforeunload',event=>{
  if(!saving&&editorDirty()){event.preventDefault();event.returnValue='';}
 });
 restoreSelections();
<?php if ($ready && $project && isset($lines[$selectedName])): ?>
const inventory=<?= json_encode($inventory,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const existing=<?= json_encode($selectedLinks,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const rentedQuantity=<?= (int) $lines[$selectedName] ?>;
const form=document.getElementById('mappingForm'),rows=document.getElementById('mappingRows');
const summary=document.getElementById('allocationSummary'),save=document.getElementById('saveMapping');
const add=document.getElementById('addMapping'),discard=document.getElementById('discardMapping');
let rowIndex=0;
const mode=()=>form.querySelector('input[name="mode"]:checked').value;
function addRow(link={}){
 const row=document.createElement('div');row.className='mapping-row';
 const index=rowIndex++;
 const a=document.createElement('label');a.textContent='Inventory record';
 const select=document.createElement('select');select.name='links['+index+'][inventory_id]';select.required=true;select.add(new Option('Choose inventory record',''));
 for(const i of inventory)select.add(new Option([i.product_name,i.description,i.unit,i.product_code,'Total: '+(i.quantity??'Unconfirmed')].filter(Boolean).join(' · '),i.id));
 select.value=String(link.inventory_id??'');a.append(select);
 const b=document.createElement('label');const qtyTitle=document.createElement('span');qtyTitle.textContent='Quantity';b.append(qtyTitle);
 const input=document.createElement('input');input.type='number';input.min='1';input.max=String(rentedQuantity);input.step='1';input.name='links['+index+'][quantity]';input.value=String(link.allocated_quantity??rentedQuantity);b.append(input);
 const remove=document.createElement('button');remove.type='button';remove.textContent='×';remove.setAttribute('aria-label','Remove inventory record');
 remove.onclick=()=>{row.remove();refresh();};select.onchange=refresh;input.oninput=refresh;row.append(a,b,remove);rows.append(row);
}
function currentLinks(){return JSON.stringify([mode(),[...rows.children].map(r=>[r.querySelector('select').value,mode()==='split'?r.querySelector('input').value:null]).sort((a,b)=>a[0].localeCompare(b[0]))]);}
existing.forEach(addRow);
const originalLinks=currentLinks();
function refresh(){
 const split=mode()==='split',list=[...rows.children],selected=list.map(r=>r.querySelector('select').value);
 let total=0,allValid=true;
 list.forEach(r=>{
  const input=r.querySelector('input');const label=r.querySelector('label:nth-child(2) span');
  label.textContent=split?'Allocated quantity':'Units used';
  input.readOnly=!split;input.required=split;
  if(!split)input.value=String(rentedQuantity);
  const amount=Number(input.value);
  if(split){total+=amount;if(!Number.isInteger(amount)||amount<1||amount>rentedQuantity)allValid=false;}
 });
 const distinct=selected.every(Boolean)&&new Set(selected).size===selected.length;
 const complete=!list.length||(distinct&&allValid&&(!split||total===rentedQuantity));
 summary.textContent=!list.length?'No linked inventory records.':!distinct?'Select a different inventory record in each row.':split?`Allocated: ${total} / ${rentedQuantity} units`:`${rentedQuantity} unit(s) will be counted against each selected component.`;
 summary.className='allocation-summary'+(!complete?' review':'');
 const locked=saving||switching||!selectionMatches();
 add.disabled=locked||list.length>=50;save.disabled=locked||!window.DocubizConfirm||!complete||currentLinks()===originalLinks;
 discard.disabled=locked||currentLinks()===originalLinks;
}
form.querySelectorAll('input[name="mode"]').forEach(r=>r.addEventListener('change',refresh));
add.onclick=()=>{if(!saving&&!switching&&selectionMatches()&&rows.children.length<50){addRow();refresh();}};
editorDirty=()=>currentLinks()!==originalLinks;
refreshEditor=refresh;
form.addEventListener('submit',async e=>{
 e.preventDefault();refresh();if(save.disabled||!form.reportValidity())return;
 if(await DocubizConfirm.request('Save event inventory links?',rows.children.length?'These links apply only to this agreement and rental item.':'Remove all links for this agreement item? Its availability will be unconfirmed.','Save Links')){
  refresh();if(!save.disabled&&selectionMatches()&&form.reportValidity()){startNavigation();HTMLFormElement.prototype.submit.call(form);}
 }
});
discard.onclick=async()=>{
 if(saving||switching)return;
 if(await allowDiscard()){startNavigation();location.href=<?= json_encode(rmUrl($selectedId,$selectedName),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;}
};
<?php endif; ?>
 document.getElementById('backInventory').addEventListener('click',async event=>{
  event.preventDefault();
  if(saving||switching)return;
  if(await allowDiscard()){startNavigation();location.href='inventory.php';}
 });
 syncNavigation();
})();
</script>
</body></html>
