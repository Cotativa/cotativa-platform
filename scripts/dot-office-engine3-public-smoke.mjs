import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {OFFICE3_PLAN, OFFICE3_PLAN_VERSION} from '../admin/assets/dot-office-engine3-plan.js';
import {
  OFFICE3_BEHAVIOR_VERSION, createOffice3Behavior
} from '../admin/assets/dot-office-engine3-behavior.js';

// Public source-only QA. Do not inspect, require, create or fake
// deploy/release.json: full release remains intentionally blocked.
assert.equal(OFFICE3_PLAN_VERSION,'cotativa-diorama-world-v3.0');
assert.equal(OFFICE3_BEHAVIOR_VERSION,'delegation-agents-v3');
assert.equal(OFFICE3_PLAN.stations.length,14);
assert.ok(OFFICE3_PLAN.navigation.nodes.length>=15);
const engine=readFileSync(new URL('../admin/assets/dot-office-engine3.js',import.meta.url),'utf8');
const loader=readFileSync(new URL('../admin/assets/dot-office-source-loader.js',import.meta.url),'utf8');
const notice=readFileSync(new URL('../admin/assets/THIRD_PARTY_NOTICES.txt',import.meta.url),'utf8');
assert.ok(engine.includes("renderer:'office-engine-3'"));
assert.ok(engine.includes('createMiniAgent('));
assert.ok(engine.includes('RoundedBoxGeometry'));
assert.ok(engine.includes('findAvatarClip('));
assert.ok(engine.includes('buildOperationsScreen'));
assert.ok(notice.includes('Quaternius Animated Men / Animated Women'));
assert.ok(notice.includes('CC0 1.0 Universal'));
assert.ok(!loader.includes('await import(source)'),'Remote JS may not execute in admin');
assert.ok(!loader.includes('https://cdn.jsdelivr.net/gh/'));
const behavior=createOffice3Behavior({
  plan:OFFICE3_PLAN,
  toWorld:(x,y)=>({x:x/1000-9,z:y/1000-6.25})
});
assert.ok(behavior && typeof behavior.sync==='function');
assert.ok(behavior && typeof behavior.update==='function');
console.log('DOT_OFFICE_ENGINE3_PUBLIC_SMOKE_OK stations='+OFFICE3_PLAN.stations.length);
