'use strict';
// Minimal DOM harness: exercises the actual editor script, not browser rendering.
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),assert=require('node:assert/strict');
const file=fs.readFileSync(path.join(__dirname,'..','rental_inventory_mapping.php'),'utf8');
const raw=file.match(/<script>([\s\S]*?)<\/script>/)[1];
const inventory=[{id:1,product_name:'Variant A',quantity:100},{id:2,product_name:'Variant B',quantity:100}];
const script=raw
 .replace(/const inventory=<\?=[\s\S]*?\?>;/,'const inventory='+JSON.stringify(inventory)+';')
 .replace(/const existing=<\?=[\s\S]*?\?>;/,'const existing=[];')
 .replace(/const rentedQuantity=<\?=[\s\S]*?\?>;/,'const rentedQuantity=40;')
 .replace(/<\?=[\s\S]*?\?>/g,'"test-url"');
let mode='components';
class El {
 constructor(tag='div'){this.tag=tag;this.children=[];this.handlers={};this.value='';this.disabled=false;this.textContent='';}
 append(...items){for(const i of items){i.parent=this;this.children.push(i);}}
 add(){/* option labels do not affect the tested allocation math */}
 addEventListener(name,fn){this.handlers[name]=fn;}
 remove(){this.parent.children=this.parent.children.filter(x=>x!==this);}
 querySelector(selector){
  if(selector==='input[name="mode"]:checked')return {value:mode};
  if(selector==='label:nth-child(2) span')return this.children[1].children[0];
  const walk=e=>{for(const c of e.children){if(c.tag===selector)return c;const n=walk(c);if(n)return n;}return null;};
  return walk(this);
 }
 querySelectorAll(){return [radio1,radio2];}
 setAttribute(){}
 reportValidity(){return true;}
}
const radio1=new El('input'),radio2=new El('input');
const ids=Object.fromEntries(['mappingForm','mappingRows','allocationSummary','saveMapping','addMapping','discardMapping','agreementForm','itemForm','backInventory'].map(id=>[id,new El()]));
let confirmed=false,submits=0,prompt=null;
const context={
 document:{getElementById:id=>ids[id],createElement:tag=>new El(tag)},
 Option:class{constructor(label,value){this.label=label;this.value=value}},
 window:{DocubizConfirm:true,addEventListener(){}},
 DocubizConfirm:{async request(...args){prompt=args;return confirmed;}},
 HTMLFormElement:{prototype:{submit(){submits++;}}},
 location:{href:''}
};
vm.createContext(context);vm.runInContext(script,context);
const rows=ids.mappingRows,save=ids.saveMapping,add=ids.addMapping,summary=ids.allocationSummary;
const rowAt=i=>rows.children[i];
const select=(i,value)=>{rowAt(i).querySelector('select').value=String(value);rowAt(i).querySelector('select').onchange();};
const qty=(i,value)=>{rowAt(i).querySelector('input').value=String(value);rowAt(i).querySelector('input').oninput();};
const event={preventDefault(){}};
(async()=>{
 assert(save.disabled,'empty initial form not dirty');
 add.onclick();assert(save.disabled,'empty new row invalid');
 select(0,1);assert(!save.disabled);assert(summary.textContent.includes('40 unit(s)'));
 add.onclick();select(1,1);assert(save.disabled,'duplicate link blocked');
 select(1,2);assert(!save.disabled);
 mode='split';radio2.handlers.change();assert(save.disabled,'80/40 split invalid');
 qty(0,15);qty(1,25);assert(!save.disabled);assert(summary.textContent.includes('40 / 40'));
 await ids.mappingForm.handlers.submit(event);assert.equal(submits,0);assert(prompt[1].includes('only to this agreement'));
 confirmed=true;await ids.mappingForm.handlers.submit(event);assert.equal(submits,1);
 mode='components';radio1.handlers.change();assert(!save.disabled);assert.equal(rowAt(0).querySelector('input').value,'40');
 rowAt(1).children[2].onclick();rowAt(0).children[2].onclick();
 assert(save.disabled,'empty form matches original');
 console.log('PASS: event editor multi-record selection, duplicate prevention, full/split quantity validation, save confirmation, clearing rows.');
})().catch(e=>{console.error(e);process.exitCode=1;});
