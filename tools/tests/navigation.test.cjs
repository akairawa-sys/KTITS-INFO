const test = require('node:test');
const assert = require('node:assert/strict');

global.window = {};
require('../../docs/js/demo-data.js');
require('../../js/terminals.js');
require('../../js/map.js');
const plans = window.__STATIC_BOOTSTRAP__.FLOOR_PLANS;
const { routeTo } = window.KioskMap;
const profiles = window.KTITS_TERMINALS;

for (const [id, {origin}] of Object.entries(profiles)) {
  test('All mapped classrooms reachable from terminal ' + id, () => {
    let count = 0;
    for (const plan of plans) {
      for (const room of plan.rooms.filter(room => room.type === 'aud')) {
        const route = routeTo(plans, origin, plan.key, room);
        assert.equal(route.error, '', plan.key + '/' + room.id);
        assert.equal(route.floorKeys[0], origin.plan);
        assert.equal(route.floorKeys.at(-1), plan.key);
        count++;
      }
    }
    assert.equal(count, 63);
  });
}

test('Missing passage does not create a shortcut', () => {
  const floors = plans.filter(plan => plan.key !== 'lk1s');
  const room = floors.find(plan => plan.key === 'uk3').rooms.find(r => r.id === '324');
  assert.ok(routeTo(floors, profiles[2].origin, 'uk3', room).error);
});

test('Missing origin and missing floor return an error', () => {
  const room = plans[0].rooms[0];
  assert.ok(routeTo(plans, {}, plans[0].key, room).error);
  assert.ok(routeTo(plans, profiles[1].origin, 'missing', room).error);
});
