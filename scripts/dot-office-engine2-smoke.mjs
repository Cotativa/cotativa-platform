import assert from 'node:assert/strict';
import {OFFICE_MAP,OFFICE_MAP_VERSION} from '../admin/assets/dot-office-map.js';
import {DOT_DUTY,resolveDotDuty} from '../admin/assets/dot-office-duty.js';
import {OfficeSimulation,SIM_STATE} from '../admin/assets/dot-office-sim.js';

assert.equal(OFFICE_MAP_VERSION,'approved-navigation-v2');
assert.equal(OFFICE_MAP.navmesh.engine,'three-pathfinding');
assert.equal(resolveDotDuty({enabled:true,isManager:false,jobId:10}),DOT_DUTY.WORK);
assert.equal(resolveDotDuty({enabled:true,isManager:true,supervisorBusy:true}),DOT_DUTY.SUPERVISE);
assert.equal(resolveDotDuty({enabled:true,isManager:false,jobId:0,queueDepth:0}),DOT_DUTY.IDLE);

const cfg=OFFICE_MAP.navmesh;
const cell=cfg.cellSize;
const radius=cfg.agentRadius;
const floor=OFFICE_MAP.floor;
const inset=cfg.floorInset;
const minX=floor.x-floor.width/2+inset;
const maxX=floor.x+floor.width/2-inset;
const minZ=floor.z-floor.depth/2+inset;
const maxZ=floor.z+floor.depth/2-inset;
const blockers=[
  ...OFFICE_MAP.navmeshBlockers,
  ...OFFICE_MAP.barriers.filter(item=>item.collision!==false)
].map(item=>({
  minX:item.x-item.w/2-radius,maxX:item.x+item.w/2+radius,
  minZ:item.z-item.d/2-radius,maxZ:item.z+item.d/2+radius
}));

const xs=[],zs=[];
for(let x=minX+cell/2;x<=maxX-cell/2+1e-6;x+=cell)xs.push(x);
for(let z=minZ+cell/2;z<=maxZ-cell/2+1e-6;z+=cell)zs.push(z);
const free=new Set(),half=cell/2;
for(let iz=0;iz<zs.length;iz++)for(let ix=0;ix<xs.length;ix++){
  const x=xs[ix],z=zs[iz];
  const blocked=blockers.some(b=>!(x+half<=b.minX||x-half>=b.maxX||z+half<=b.minZ||z-half>=b.maxZ));
  if(!blocked)free.add(ix+','+iz);
}
const nearest=p=>{
  let best=null,bestD=Infinity;
  for(const key of free){
    const [ix,iz]=key.split(',').map(Number);
    const d=(xs[ix]-p.x)**2+(zs[iz]-p.z)**2;
    if(d<bestD){bestD=d;best={ix,iz,d:Math.sqrt(d)};}
  }
  return best;
};
const spawn=nearest(OFFICE_MAP.nodes.e1);
const visited=new Set([spawn.ix+','+spawn.iz]);
const queue=[[spawn.ix,spawn.iz]];
while(queue.length){
  const [ix,iz]=queue.shift();
  for(const [dx,dz] of [[1,0],[-1,0],[0,1],[0,-1]]){
    const key=(ix+dx)+','+(iz+dz);
    if(free.has(key)&&!visited.has(key)){visited.add(key);queue.push([ix+dx,iz+dz]);}
  }
}
assert.equal(visited.size,free.size,'approved navmesh must be one connected walkable region');

let routeCalls=0;
let clock=0;
const simulation=new OfficeSimulation({
  now:()=>clock,
  routeProvider:({start,end})=>{
    routeCalls++;
    return [
      {x:(start.x+end.x)/2,z:(start.z+end.z)/2,kind:'navmesh-test'},
      {x:end.x,z:end.z,kind:'navmesh-test'}
    ];
  }
});
simulation.defineAgentWorkstation('dot-test','operations',{x:-2.45,z:2.21},{approach:'n8',facing:Math.PI});
simulation.registerAgent({id:'dot-test',station:'operations',position:{x:OFFICE_MAP.nodes.e1.x,z:OFFICE_MAP.nodes.e1.z}});
simulation.syncSnapshot({
  metrics:{owned_jobs:1,pending:0,retry:0,needs_user:0},
  agents:[{id:'dot-test',station:'operations',enabled:true,current_job_id:77,job_status:'processing',queue_depth:1}]
});
for(let i=0;i<500;i++){
  clock+=100;simulation.update(.1);
  if(simulation.getAgent('dot-test')?.state===SIM_STATE.WORKING)break;
}
assert.ok(routeCalls>0,'runtime route provider must be used');
assert.equal(simulation.getAgent('dot-test')?.state,SIM_STATE.WORKING);
assert.equal(simulation.getAgent('dot-test')?.duty,DOT_DUTY.WORK);

for(const [id,node] of Object.entries(OFFICE_MAP.nodes)){
  const n=nearest(node);
  assert.ok(visited.has(n.ix+','+n.iz),id+' must resolve into connected walkable space');
  assert.ok(n.d<=1.1,id+' is too far from the navmesh');
}

console.log('Office Engine 2 map/duty smoke passed',JSON.stringify({
  map:OFFICE_MAP_VERSION,
  cells:free.size,
  connected:visited.size,
  duty:'ok',
  routeProviderCalls:routeCalls
}));
