import assert from 'node:assert/strict';
import {OfficeSimulation,SIM_STATE} from '../admin/assets/dot-office-sim.js';

let now=0;
const sim=new OfficeSimulation({now:()=>now});
sim.meetingCooldownMs=999999;
sim.idleDecisionMs=999999;

sim.defineAgentWorkstation('dot-content','content',{x:8.2,z:-1.0},{facing:Math.PI});
sim.defineAgentWorkstation('dot-content-video','content',{x:9.8,z:-1.0},{facing:Math.PI});

sim.registerAgent({id:'dot-content',name:'Editorial',station:'content',position:{x:6.55,z:3.35}});
sim.registerAgent({id:'dot-content-video',name:'Vídeo',station:'content',position:{x:6.55,z:3.35}});

sim.syncSnapshot({
  metrics:{owned_jobs:2,needs_user:0},
  agents:[
    {id:'dot-content',name:'Editorial',station:'content',enabled:true,current_job_id:101,job_status:'processing',queue_depth:1},
    {id:'dot-content-video',name:'Vídeo',station:'content',enabled:true,current_job_id:102,job_status:'processing',queue_depth:1}
  ]
});

for(let i=0;i<300;i++){
  now+=100;sim.update(.1);
  if(
    sim.getAgent('dot-content')?.state===SIM_STATE.WORKING &&
    sim.getAgent('dot-content-video')?.state===SIM_STATE.WORKING
  )break;
}

const editorial=sim.getAgent('dot-content');
const video=sim.getAgent('dot-content-video');
assert.equal(editorial.state,SIM_STATE.WORKING);
assert.equal(video.state,SIM_STATE.WORKING);
assert.equal(editorial.targetResource,'work:dot-content');
assert.equal(video.targetResource,'work:dot-content-video');
assert.notDeepEqual(editorial.position,video.position,'specialists must not share a desk position');

const resources=sim.debug().resources;
assert.equal(resources.find(r=>r.id==='work:dot-content')?.occupied,1);
assert.equal(resources.find(r=>r.id==='work:dot-content-video')?.occupied,1);

console.log('Personal specialist workstation smoke passed');
