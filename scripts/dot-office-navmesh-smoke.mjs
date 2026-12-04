import assert from 'node:assert/strict';
import {OFFICE_MAP,OFFICE_MAP_VERSION,officeMapEdges,officeMapWorkstationApproach} from '../admin/assets/dot-office-map.js';
import {OfficeSimulation} from '../admin/assets/dot-office-sim.js';

const canonicalNodes=Object.keys(OFFICE_MAP.nodes).filter(id=>/^n\d+$/.test(id));
assert.equal(OFFICE_MAP_VERSION,'approved-navigation-v2');
assert.equal(canonicalNodes.length,20,'approved office must expose N1..N20 circulation nodes');
assert.ok(OFFICE_MAP.nodes.e1,'approved office must expose the E1 spawn');
assert.equal(OFFICE_MAP.scale.mainCorridorMeters,1.2);
assert.ok(OFFICE_MAP.obstacles.length>=8,'fixed obstacle geometry must be declared');
assert.ok(OFFICE_MAP.navmeshBlockers.length>=14,'precise navmesh blockers must be declared');
assert.equal(OFFICE_MAP.navmesh.engine,'three-pathfinding');
assert.ok(officeMapEdges().length>=20,'approved circulation graph must have enough connected lanes');

for(const station of ['manager','operations','social','content','seo','engineering']){
  const approach=officeMapWorkstationApproach(station,0);
  assert.ok(OFFICE_MAP.nodes[approach],station+' needs a canonical approach node');
}

const sim=new OfficeSimulation({now:()=>0});
for(const id of canonicalNodes){
  const route=sim.findPath('e1',id);
  assert.ok(route.length>0,'E1 must reach '+id);
  assert.equal(route[0],'e1');
  assert.equal(route.at(-1),id);
}

sim.registerAgent({
  id:'route-rejoin-test',
  name:'Route Rejoin',
  station:'operations',
  position:{x:-1.05,z:-3.85}
});
const routed=sim.routeAgent('route-rejoin-test','n16',{activity:'test'});
assert.equal(routed,true);
const rejoin=sim.getAgent('route-rejoin-test');
assert.equal(rejoin.path[0],'n20','interrupted movement must rejoin a canonical node before rerouting');

console.log('Approved office navigation smoke passed',JSON.stringify({
  version:OFFICE_MAP_VERSION,
  nodes:canonicalNodes.length,
  edges:OFFICE_MAP.edges.length,
  obstacles:OFFICE_MAP.obstacles.length
}));
