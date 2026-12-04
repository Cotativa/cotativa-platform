import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {OFFICE3_PLAN,OFFICE3_PLAN_VERSION} from '../admin/assets/dot-office-engine3-plan.js';
import {OFFICE3_BEHAVIOR_VERSION,resolveOfficeRoster,stationDepartment,createOffice3Behavior} from '../admin/assets/dot-office-engine3-behavior.js';

assert.equal(OFFICE3_PLAN_VERSION,'cotativa-diorama-world-v3.0');
assert.equal(OFFICE3_BEHAVIOR_VERSION,'delegation-agents-v3');
assert.equal(OFFICE3_PLAN.stations.length,14,'official plan must expose P1–P14');
assert.ok(OFFICE3_PLAN.navigation.nodes.length>=15,'spatial world must expose connected navigation anchors');
assert.equal(OFFICE3_PLAN.navigation.spawn.id,'E1');
assert.ok(OFFICE3_PLAN.zones.length>=10);
assert.ok(OFFICE3_PLAN.walls.length>=6);
assert.ok(OFFICE3_PLAN.furniture.length>=10);

const stationIds=OFFICE3_PLAN.stations.map(s=>s.id);
assert.deepEqual(stationIds,Array.from({length:14},(_,i)=>'P'+(i+1)));
const expectedByDepartment={manager:1,operations:3,social:2,content:3,seo:3,engineering:2};
for(const [department,count] of Object.entries(expectedByDepartment)){
  assert.equal(OFFICE3_PLAN.stations.filter(s=>s.department===department).length,count,'bad seating: '+department);
}
assert.equal(new Set(stationIds).size,14);

const zoneIds=new Set(OFFICE3_PLAN.zones.map(z=>z.id));
for(const station of OFFICE3_PLAN.stations){
  assert.ok(zoneIds.has(station.department),station.id+' must belong to an official zone');
  assert.ok(station.x>=0&&station.x<=OFFICE3_PLAN.site.width);
  assert.ok(station.y>=0&&station.y<=OFFICE3_PLAN.site.depth);
}

const planned=Array.from({length:14},(_,i)=>({
  id:'dot-'+i,
  name:'Dot '+i,
  station:i===0?'manager':['operations','social','content','seo','engineering'][(i-1)%5],
  enabled:true,
  meta:{seat_index:i%3}
}));
const roster=resolveOfficeRoster({
  office:{future_staffing:planned},
  agents:[{id:'dot-1',station:'operations',enabled:false,current_job_id:0}]
});
assert.equal(roster.length,14,'visual roster must keep all 14 official employees');
assert.equal(new Set(roster.map(r=>r.id)).size,14,'visual roster must not duplicate agents');
assert.equal(stationDepartment({station:'engineering'}),'engineering','English department key must map to Engineering');
assert.equal(stationDepartment({station:'Infra'}),'engineering','Infrastructure roles must map to Engineering');
const plannedSeats=[
  {id:'dot-manager',station:'manager',meta:{seat_index:0}},
  ...Object.entries({operations:3,social:2,content:3,seo:3,engineering:2}).flatMap(([station,count])=>
    Array.from({length:count},(_,i)=>({id:station+'-'+i,station,meta:{seat_index:i}})))
];
const world=createOffice3Behavior({plan:OFFICE3_PLAN,toWorld:(x,y)=>({x:x/1000-9,z:y/1000-6.25})});
const snap={office:{future_staffing:plannedSeats},agents:[
  {id:'content-0',station:'content',enabled:true,current_job_id:101},
  {id:'content-1',station:'content',enabled:false,current_job_id:0}
]};
world.sync(snap);
assert.equal(new Set(world.getAgents().map(a=>a.poi.id)).size,14,'every visual agent needs a separate workstation');
assert.ok(!['working','walking-to-work'].includes(world.getAgent('content-1').state),'disabled staff cannot simulate work');
assert.equal(world.getAgent('content-0').state,'walking-to-work');
for(let i=0;i<3000;i++)world.update(1/60);
assert.equal(world.getAgent('content-0').state,'working','assigned job should begin in a real work state');
world.sync({office:{future_staffing:plannedSeats},agents:[{id:'content-0',station:'content',enabled:true,current_job_id:0}]});
for(let i=0;i<3000;i++)world.update(1/60);
assert.equal(world.getAgent('content-0').state,'idle','completed work must return to available');
assert.ok(roster.every(r=>r.visual_enabled===true),'official roster must stay visually populated');
assert.equal(roster.find(r=>r.id==='dot-1')?.operational_enabled,false,'runtime disable must not erase visual roster');

const engine=readFileSync(new URL('../admin/assets/dot-office-engine3.js',import.meta.url),'utf8');
const behavior=readFileSync(new URL('../admin/assets/dot-office-engine3-behavior.js',import.meta.url),'utf8');
const bootstrap=readFileSync(new URL('../admin/assets/dot-office-bootstrap.js',import.meta.url),'utf8');
const publicLoader=readFileSync(new URL('../admin/assets/dot-office-source-loader.js',import.meta.url),'utf8');
const dotAgent=readFileSync(new URL('../admin/app/dot_agent.php',import.meta.url),'utf8');
const notices=readFileSync(new URL('../admin/assets/THIRD_PARTY_NOTICES.txt',import.meta.url),'utf8');
const deployCenter=readFileSync(new URL('../admin/app/deploy_center.php',import.meta.url),'utf8');
const release=JSON.parse(readFileSync(new URL('../deploy/release.json',import.meta.url),'utf8'));

assert.ok(engine.includes("renderer:'office-engine-3'"));
assert.ok(engine.includes("version:'4.29.48-diorama'"));
assert.ok(engine.includes("foundation:'delegation-agents-real-v1'"));
assert.equal(OFFICE3_PLAN.camera.kind,'orthographic');
assert.ok(engine.includes('new THREE.OrthographicCamera'));
assert.ok(engine.includes('const DIORAMA_CHARACTERS=true'));
assert.ok(engine.includes('function createMiniAgent('));
assert.ok(engine.includes('function animateMiniAgent('));
assert.ok(engine.includes("root.dataset.dotHumanRenderer='diorama-mesh'"));
assert.ok(engine.includes("qualityMode='adaptive'"));
assert.ok(engine.includes("design:'premium-isometric-diorama'"));
assert.ok(engine.includes('outer-left-'),'diorama needs camera-side wall cutaway');
assert.ok(engine.includes('reducedGraphics'),'mobile rendering needs quality profile');
assert.ok(engine.includes('RoundedBoxGeometry'));
assert.ok(engine.includes('SSAOPass'));
assert.ok(engine.includes('RoomEnvironment'));
assert.ok(engine.includes('UnrealBloomPass'));
assert.ok(engine.includes('buildOperationsScreen'));
assert.ok(engine.includes('addStrategyPanels'));
assert.equal(OFFICE3_PLAN.site.width,18000);
assert.equal(OFFICE3_PLAN.site.depth,12500);

for(let i=0;i<OFFICE3_PLAN.stations.length;i++)for(let j=i+1;j<OFFICE3_PLAN.stations.length;j++){
  const a=OFFICE3_PLAN.stations[i],b=OFFICE3_PLAN.stations[j];
  assert.ok(Math.hypot(a.x-b.x,a.y-b.y)>=1200,`stations ${a.id}/${b.id} are overcrowded`);
}

// New animated civilian layer.
assert.ok(engine.includes("QUATERNIUS_SOURCE_REF='2d827a479ef7a44938372ca07d24c0faffb43b1d'"));
for(const asset of [
  'civilian_casual.glb','civilian_man.glb','civilian_longsleeve.glb',
  'civilian_suit.glb','civilian_woman.glb','civilian_woman2.glb'
])assert.ok(engine.includes(asset),asset+' must be wired');
assert.ok(engine.includes('new THREE.AnimationMixer(model)'));
assert.ok(engine.includes("findAvatarClip(template.animations,'Idle')"));
assert.ok(engine.includes("findAvatarClip(template.animations,'Walk')"));
assert.ok(engine.includes("findAvatarClip(template.animations,'Sitting')"));
assert.ok(engine.includes("findAvatarClip(template.animations,'Standing')"));
assert.ok(engine.includes("root.dataset.dotHumanRenderer='quaternius-cc0'"));
assert.ok(engine.includes("humanRenderer:DIORAMA_CHARACTERS?'diorama-mesh':avatarTemplates.length?"),'miniature style must be the primary renderer');
assert.ok(engine.includes('behavior.getAgents().filter'));
assert.ok(engine.includes("String(state.state||'').startsWith('walking-')"));
assert.ok(engine.includes("state.state==='sitting-down'||state.state==='working'"));
assert.ok(engine.includes("state.state==='standing-up'"));
assert.ok(engine.includes('applyDeskWorkOverlay'));
assert.ok(engine.includes('animateRealisticStaff(elapsed,dt)'));

// Rejected placeholder mechanics may not return.
assert.ok(!engine.includes('models.readyplayer.me'),'Ready Player Me placeholder set must stay removed');
assert.ok(!engine.includes("model.position.y=-.40"),'fixed seated offset must stay removed');
assert.ok(!engine.includes('anchorAvatarToSeat'),'manual pelvis-offset seating must stay removed');
assert.ok(!engine.includes('SEATED_HIP_CLEARANCE'),'manual seat height guessing must stay removed');
assert.ok(!engine.includes('dot-office/models/'),'Engine 3 must not import rejected legacy office models');
assert.ok(!engine.includes('human_male'),'Engine 3 must not reuse old humanoids');

// Behavior must contain explicit physical transitions instead of sliding.
assert.ok(behavior.includes('resolveOfficeRoster'));
assert.ok(behavior.includes("raw.includes('engineer')"));
assert.ok(behavior.includes('agent?.operational_enabled===false||agent?.roster_only'),'reserved agents must not simulate work');
assert.ok(behavior.includes("a.state='sitting-down'"));
assert.ok(behavior.includes("a.state='standing-up'"));
assert.ok(behavior.includes("a.state='walking-to-idle'"));
assert.ok(behavior.includes("a.state='working'"));
assert.ok(behavior.includes("seat:{x:seat.x,z:seat.z,y:.535}"));

assert.ok(dotAgent.includes("'future_staffing'=>["));
assert.ok(!dotAgent.slice(dotAgent.indexOf('function adm_dot_snapshot'),dotAgent.indexOf('function adm_dot_context_text')).includes('adm_dot_dispatch_pending'),'GET snapshot must never mutate jobs');
assert.ok(dotAgent.includes('JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT'),'embedded office JSON must be HTML-safe');
for(const id of [
  'dot-manager','dot-primary','dot-operations-monitor','dot-operations-autopilot',
  'dot-social','dot-social-designer','dot-content','dot-content-video',
  'dot-content-image','dot-seo','dot-seo-audit','dot-seo-links',
  'dot-engineering','dot-engineering-infra'
])assert.ok(dotAgent.includes("'id'=>'"+id+"'"),id+' missing from official staffing');

assert.ok(notices.includes('Quaternius Animated Men / Animated Women'));
assert.ok(notices.includes('CC0 1.0 Universal'));
assert.ok(notices.includes('No 3D assets from The Delegation are copied into Cotativa.'));

assert.ok(bootstrap.includes("dot-office-engine3.js?v=4.29.48-diorama"));
assert.ok(dotAgent.includes('data-dot-visual-source="same-origin"'),'authenticated Admin must load trusted same-origin code');
assert.ok(dotAgent.includes('dot-office-source-loader.js?v=4.29.48-public'));
assert.ok(publicLoader.includes("await import('./dot-office-bootstrap.js?v=4.29.48-diorama')"),'only same-origin JS may execute');
assert.ok(!publicLoader.includes('https://cdn.jsdelivr.net/gh/'),'never import public CDN JavaScript in an authenticated Admin');
assert.ok(!publicLoader.includes('await import(source)'),'remote dynamic import must remain forbidden');
assert.ok(!dotAgent.includes('dot_office_public_enabled'),'do not expose remote-script activation in settings');
assert.ok(publicLoader.includes('413142951d1fb7fe1694da9aa18ec0b52531d694'),'public test release provenance must be documented');
assert.ok(!bootstrap.includes("dot-office-living3d.js"),'rejected legacy renderer must stay disabled');
assert.ok(bootstrap.includes("Office Engine 3 não iniciou"));

assert.equal(release.version,'4.29.48','DOT Office release must be publishable by Deploy Center');
assert.ok(/^[a-f0-9]{40}$/.test(release.source_ref),'deployment must pin immutable source code');
const paths=new Set(release.files.map(f=>typeof f==='string'?f:f.path));
for(const path of [
 'admin/app/core.php','admin/app/dot_agent.php','admin/app/deploy_center.php',
 'admin/assets/admin.css','admin/assets/admin.js','admin/assets/dot-office-bootstrap.js',
 'admin/assets/dot-office-engine3-behavior.js','admin/assets/dot-office-engine3-plan.js',
 'admin/assets/dot-office-engine3.js','admin/assets/dot-office-source-loader.js'
])assert.ok(paths.has(path),'Dot Office release missing '+path);
assert.equal(paths.size,release.files.length,'release must not contain duplicate paths');
assert.ok(deployCenter.includes('TOKEN_PARSE'),'private deploy must parse PHP before writing');
assert.ok(deployCenter.includes("DEPLOY_CLI_LINT_BLOCKED"),'compatible PHP -l failures must block deploy');
assert.ok(deployCenter.includes("if(version_compare($version,$minimumCliVersion,'<')) continue;"),'CLI parser must be at least as recent as live PHP');

console.log('Office Engine 3 Premium Diorama v4.29.48 smoke passed',JSON.stringify({
  plan:OFFICE3_PLAN_VERSION,
  behavior:OFFICE3_BEHAVIOR_VERSION,
  stations:OFFICE3_PLAN.stations.length,
  roster:roster.length,
  avatarAssets:6,
  localMiniatures:true
}));
