import assert from 'node:assert/strict';
import {OfficeSimulation,SIM_STATE} from '../admin/assets/dot-office-sim.js';

let now=0;
const sim=new OfficeSimulation({now:()=>now});
sim.meetingCooldownMs=999999;
sim.idleDecisionMs=999999;

sim.defineAgentWorkstation('dot-manager','manager',{x:-9.2,z:-4.7},{facing:Math.PI});
sim.defineManagerControl({x:.10,z:-6.55});
sim.registerAgent({id:'dot-manager',name:'Gerente Dot',station:'manager',position:{x:-9.2,z:-4.7}});

sim.syncSnapshot({
  metrics:{owned_jobs:2,needs_user:0,pending:2,retry:0},
  agents:[{id:'dot-manager',name:'Gerente Dot',station:'manager',enabled:true,current_job_id:0,queue_depth:2}]
});

for(let i=0;i<600;i++){
  now+=100;sim.update(.1);
  if(sim.getAgent('dot-manager')?.state===SIM_STATE.SUPERVISING)break;
}
const manager=sim.getAgent('dot-manager');
assert.equal(manager.state,SIM_STATE.SUPERVISING);
assert.equal(manager.targetResource,'manager:control');
assert.equal(manager.seated,false);

sim.syncSnapshot({
  metrics:{owned_jobs:0,needs_user:0,pending:0,retry:0},
  agents:[{id:'dot-manager',name:'Gerente Dot',station:'manager',enabled:true,current_job_id:0,queue_depth:0}]
});
for(let i=0;i<600;i++){
  now+=100;sim.update(.1);
  const m=sim.getAgent('dot-manager');
  if(m?.state===SIM_STATE.WORKING&&m?.animation==='desk-idle')break;
}
const idleManager=sim.getAgent('dot-manager');
assert.equal(idleManager.state,SIM_STATE.WORKING);
assert.equal(idleManager.targetResource,'work:dot-manager');

console.log('Supervisor command center smoke passed');
