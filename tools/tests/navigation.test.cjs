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

test('Dijkstra prefers a shorter corridor with more edges', () => {
  const room = { id:'101', x:10, y:0, w:2, h:2 };
  const floor = { key:'uk1', rooms:[room], route_nodes:[
    { id:1, kind:'entrance', room_key:'entrance', x:0, y:0 },
    { id:2, x:1, y:50 }, { id:3, x:3, y:0 }, { id:4, x:6, y:0 },
    { id:5, room_key:'101', x:10, y:0 }
  ], route_edges:[[1,2],[2,5],[1,3],[3,4],[4,5]].map(([node_a,node_b]) => ({node_a,node_b})) };
  room.name = '101';
  assert.deepEqual(routeTo([floor], profiles[1].origin, floor.key, room).path, [1,3,4,5]);
});
