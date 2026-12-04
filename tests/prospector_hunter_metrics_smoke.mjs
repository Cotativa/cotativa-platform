import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

// Frontend smoke with authoritative SQL snapshot and only 100 rendered leads.
// No browser, network or production connection.
const source=fs.readFileSync(new URL('../admin/assets/prospector.js',import.meta.url),'utf8');
const php=fs.readFileSync(new URL('../admin/app/prospector.php',import.meta.url),'utf8');

const start=source.indexOf('  function setStats(stats){');
const end=source.indexOf('\n  async function post(data){',start);
assert.ok(start>0 && end>start,'Locate KPI render functions');
const code=source.slice(start,end);
assert.ok(!code.includes('total:saved.length'),'No local sample as total');
assert.ok(!code.includes('qualified:saved.filter'),'No local status counts for full DB');
assert.ok(source.includes('let authoritativeStats=bootstrap.stats'),'Store SQL stats at initialization');
assert.ok(source.includes("renderSaved();recomputeLocalStats();initMap();"),'Normal page startup calls safe fallback');
assert.ok(source.includes('Exibindo '+ "'+saved.length+' de '"),'Portfolio shows sample size');
assert.ok(php.includes('adm_prospector_stats()'),'Server calculates full SQL totals');
assert.ok(php.includes("<?=$hunterEnabled?'ATIVA':'PAUSADA'?>"),'Automation state is not hardcoded');
assert.ok(php.includes('prospector_guardian_delivery_gate'),'Email status reflects Guardian gate');

const elements=new Map();
const app={querySelector(selector){
  if(!elements.has(selector))elements.set(selector,{textContent:'unchanged'});
  return elements.get(selector);
}};
const bootstrap={stats:{total:11202,qualified:4376,prospected:3030,contacted:3030,won:0}};
const context={app,bootstrap,Intl,Number,console};
const testScript=`
let authoritativeStats={...bootstrap.stats};
${code}
setStats(bootstrap.stats);
recomputeLocalStats();
`;
vm.runInNewContext(testScript,context);

const value=k=>elements.get('[data-stat="'+k+'"]')?.textContent;
assert.equal(value('total'),'11.202','Initial KPI preserves real database count');
assert.equal(value('qualified'),'4.376','Qualified count must be database-wide');
assert.equal(value('prospected'),'3.030','Prospected count must be database-wide');
assert.equal(value('won'),'0','Won count must be database-wide');
vm.runInNewContext("setStats({total:11203,qualified:4377,prospected:3030});recomputeLocalStats();",context);
assert.equal(value('total'),'11.203','Mutation updates from authoritative API stats');
assert.equal(value('qualified'),'4.377','No regression to 100 after other UI updates');
assert.equal(value('prospected'),'3.030','Partial API stats preserve untouched fields');
console.log('PROSPECTOR_HUNTER_METRICS_OK');
