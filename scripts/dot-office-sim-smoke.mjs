import assert from 'node:assert/strict';
import {OfficeSimulation,SIM_STATE} from '../admin/assets/dot-office-sim.js';

let now=0;
const sim=new OfficeSimulation({now:()=>now});
sim.meetingCooldownMs=0;
sim.meetingMinIdleMs=1200;
sim.defaultMeetingMs=4000;
sim.idleDecisionMs=2500;
sim.breakMs=1200;

sim.defineWorkstation('operations',{x:-2.15,z:2.10},{facing:Math.PI});
sim.defineWorkstation('social',{x:4.0,z:-4.0},{facing:Math.PI});
sim.defineMeetingSeat('a',{x:8.2,z:5.35});
sim.defineMeetingSeat('b',{x:9.15,z:5.35});
sim.defineLounge('a',{x:-10.2,z:5.55});
sim.defineLounge('b',{x:-9.5,z:5.55});
sim.defineCoffee({x:10.75,z:7.18});

sim.registerAgent({id:'dot-primary',name:'Dot Operações',station:'operations',position:{x:-2.15,z:2.10}});
sim.registerAgent({id:'dot-social',name:'Dot Social',station:'social',position:{x:4.0,z:-4.0}});

const idleSnapshot={
  metrics:{owned_jobs:0,needs_user:0},
  agents:[
    {id:'dot-primary',name:'Dot Operações',station:'operations',enabled:true,current_job_id:0,job_status:'idle',queue_depth:0},
    {id:'dot-social',name:'Dot Social',station:'social',enabled:true,current_job_id:0,job_status:'idle',queue_depth:0}
  ]
};
sim.syncSnapshot(idleSnapshot);

let debugIdle=null;
for(let i=0;i<120;i++){
  now+=100;sim.update(.1);
  debugIdle=sim.debug();
  if(debugIdle.meeting||debugIdle.agents.some(a=>['going_to_meeting','meeting'].includes(a.state)))break;
}
assert.ok(
  debugIdle.meeting || debugIdle.agents.some(a=>['going_to_meeting','meeting'].includes(a.state)),
  'idle agents should be able to enter a meeting flow before individual breaks'
);

const route=sim.findPath('e1','seat_operations');
assert.ok(route.length>3,'workstation route should use corridor graph');
assert.equal(route[0],'e1');
assert.equal(route.at(-1),'seat_operations');
assert.ok(route.includes('n19')&&route.includes('n5')&&route.includes('n18')&&route.includes('n6')&&route.includes('n8'),'route must follow the approved safe corridor nodes');

const workSnapshot={
  metrics:{owned_jobs:1,needs_user:0},
  agents:[
    {id:'dot-primary',name:'Dot Operações',station:'operations',enabled:true,current_job_id:991,job_status:'processing',queue_depth:1},
    {id:'dot-social',name:'Dot Social',station:'social',enabled:true,current_job_id:0,job_status:'idle',queue_depth:0}
  ]
};
sim.syncSnapshot(workSnapshot);

for(let i=0;i<220;i++){
  now+=100;
  sim.update(.1);
  if(sim.getAgent('dot-primary')?.state===SIM_STATE.WORKING)break;
}
const worker=sim.getAgent('dot-primary');
assert.equal(worker.jobId,991,'real job id must stay attached to agent');
assert.equal(worker.state,SIM_STATE.WORKING,'new job must interrupt idle/meeting and reach workstation');
assert.equal(worker.targetResource,'work:operations','agent must reserve its own workstation');
assert.ok(worker.seated,'agent must occupy workstation seat after arrival');

console.log('DOT Office Simulation smoke passed',JSON.stringify(sim.debug()));
