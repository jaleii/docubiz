<?php
// CLI-only tests. Point DOCUBIZ_ROOT at a merged test installation.
if (PHP_SAPI !== 'cli') exit;
$root = getenv('DOCUBIZ_ROOT') ?: dirname(__DIR__);
require_once $root . '/rental_event_links.php';

$checks = 0;
function check(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
}
function rejects(callable $fn, string $label): void {
    try { $fn(); } catch (InvalidArgumentException $e) { check(true, $label); return; }
    throw new RuntimeException('FAIL: ' . $label);
}
function agreement(int $id, int $qty, string $start, string $end, string $status = 'Planned', string $type = 'Rental Service Agreement', string $name = 'Monoblock chairs without cover'): array {
    return [
        'id'=>$id, 'project_name'=>'Event '.$id, 'project_type'=>$type, 'status'=>$status,
        'start_date'=>$start, 'due_date'=>$end, 'event_time'=>'08:00:00', 'rental_pullout_time'=>'20:00:00',
        'rental_items'=>json_encode([['name'=>$name,'quantity'=>$qty,'rate'=>250,'total'=>$qty*250]])
    ];
}
function link(int $project, int $inventory, ?int $allocated = null, string $name = 'Monoblock chairs without cover'): array {
    return ['project_id'=>$project,'rental_name'=>$name,'inventory_id'=>$inventory,'allocated_quantity'=>$allocated];
}
$inventory = [['id'=>1,'quantity'=>100],['id'=>2,'quantity'=>80],['id'=>3,'quantity'=>200],['id'=>4,'quantity'=>null]];
$map = array_column($inventory, null, 'id');
$now = new DateTimeImmutable('2026-12-21 12:00:00',new DateTimeZone('Asia/Manila'));
$events = [
    agreement(1,40,'2026-12-21','2026-12-22'),
    agreement(2,50,'2026-12-20','2026-12-21'),
    agreement(3,70,'2026-12-18','2026-12-20'), // past
    agreement(4,90,'2026-12-22','2026-12-24'), // future
    agreement(5,90,'2026-12-21','2026-12-23','Cancelled'),
    agreement(6,90,'2026-12-21','2026-12-23','Completed'),
    agreement(7,90,'2026-12-21','2026-12-23','Planned','Rental Quotation')
];
$links = [link(1,1),link(2,2),link(3,1),link(4,3),link(5,1),link(6,1),link(7,1)];
$s = rsCalculate($inventory,$links,$events,$now);
check($s['active']===2,'only two active agreements');
check($s['stock'][1]['in_use']===40 && $s['stock'][1]['available']===60,'event 1 allocation');
check($s['stock'][2]['in_use']===50 && $s['stock'][2]['available']===30,'event 2 independent allocation');
check($s['stock'][3]['in_use']===0,'future allocation not deducted');
check(!$s['partial'],'valid complete stock');
check($s['stock'][4]['available']===null,'unknown total retained');

$changed = $links; $changed[0]=link(1,3);
$t = rsCalculate($inventory,$changed,$events,$now);
check($t['stock'][1]['in_use']===0 && $t['stock'][3]['in_use']===40,'event 1 change isolated');
check($t['stock'][2] === $s['stock'][2],'other active event unchanged');
$past = new DateTimeImmutable('2026-12-19 12:00:00',new DateTimeZone('Asia/Manila'));
check(rsCalculate($inventory,$changed,$events,$past)['stock'][1]['in_use']===70,'past event mapping unchanged');
$future = new DateTimeImmutable('2026-12-23 12:00:00',new DateTimeZone('Asia/Manila'));
check(rsCalculate($inventory,$changed,$events,$future)['stock'][3]['in_use']===90,'future event mapping unchanged');

$split=[link(1,1,15),link(1,3,25),link(2,2)];
$t=rsCalculate($inventory,$split,$events,$now);
check($t['stock'][1]['in_use']===15 && $t['stock'][3]['in_use']===25 && !$t['partial'],'split sums to rental qty');
$bundle=[link(1,1),link(1,3),link(2,2)];
$t=rsCalculate($inventory,$bundle,$events,$now);
check($t['stock'][1]['in_use']===40 && $t['stock'][3]['in_use']===40,'bundle uses full quantity for each component');
$t=rsCalculate($inventory,[link(2,2)],$events,$now);
check($t['partial'] && $t['issues'][0]['project_id']===1 && $t['stock'][1]['in_use']===0,'missing event link never falls back to another');
$t=rsCalculate($inventory,[link(1,1,15),link(1,3,24),link(2,2)],$events,$now);
check($t['partial'] && $t['issues'][0]['reason']==='Split quantities need review' && $t['stock'][1]['in_use']===0,'outdated split not silently overcounted');
$t=rsCalculate($inventory,[link(1,1),link(2,1)],$events,$now);
check($t['stock'][1]['in_use']===90,'overlapping events sharing inventory sum quantities');
$t=rsCalculate([['id'=>1,'quantity'=>20]], [link(1,1)], [$events[0]], $now);
check($t['stock'][1]['available']===0 && $t['stock'][1]['shortage']===20,'shortage clamps availability');
check(rsEventPhase($events[2],$now)==='Past' && rsEventPhase($events[3],$now)==='Upcoming','phase labels');
$boundary = new DateTimeImmutable('2026-12-21 20:00:00',new DateTimeZone('Asia/Manila'));
check(rsCalculate($inventory,$links,$events,$boundary)['stock'][2]['in_use']===0,'exact return time releases stock');

check(rsValidateEventSelection('components',[['inventory_id'=>1,'quantity'=>999]],40,$map)===[1=>null],'billing/multiplier input ignored in full mode');
check(rsValidateEventSelection('split',[['inventory_id'=>1,'quantity'=>15],['inventory_id'=>3,'quantity'=>25]],40,$map)===[1=>15,3=>25],'valid split');
check(rsValidateEventSelection('components',[],40,$map)===[],'clear all links');
rejects(fn()=>rsValidateEventSelection('split',[['inventory_id'=>1,'quantity'=>39]],40,$map),'reject split mismatch');
rejects(fn()=>rsValidateEventSelection('components',[['inventory_id'=>1],['inventory_id'=>1]],40,$map),'reject duplicate');
rejects(fn()=>rsValidateEventSelection('components',[['inventory_id'=>999]],40,$map),'reject nonexistent inventory');
rejects(fn()=>rsValidateEventSelection('split',[['inventory_id'=>1,'quantity'=>-1]],40,$map),'reject negative quantities');
$legacy = [
 ['rental_name'=>'Long Table','inventory_id'=>3,'inventory_source'=>'2026-MAR-0028'],
 ['rental_name'=>'Kiddie Chair','inventory_id'=>1,'inventory_source'=>'custom'],
 ['rental_name'=>'Monoblock chairs without cover','inventory_id'=>2,'inventory_source'=>'2026-MAR-0012'],
];
check(rsClearDefaults($legacy)===['Long Table'=>3],'only original confirmed seed matches auto-copy');
$legacy[]=['rental_name'=>'Long Table','inventory_id'=>4,'inventory_source'=>'other'];
check(rsClearDefaults($legacy)===[],'ambiguous old mappings not auto-copied');
$r1=rsEventLinkRevision($events[0],'Monoblock chairs without cover',[link(1,1)]);
$r2=rsEventLinkRevision($events[0],'Monoblock chairs without cover',[link(1,2)]);
check($r1!==$r2,'link revision changes for changed selection');
$edited=$events[0];$edited['rental_items']=json_encode([['name'=>'Monoblock chairs without cover','quantity'=>50]]);
check($r1!==rsEventLinkRevision($edited,'Monoblock chairs without cover',[link(1,1)]),'revision changes after quantity edit');
echo "PASS: $checks event stock and validation checks\n";
