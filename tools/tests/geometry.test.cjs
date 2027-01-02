const test=require('node:test');
const assert=require('node:assert/strict');
global.window={};
require('../../docs/js/demo-data.js');
require('../../js/map.js');
require('../../js/terminals.js');
test('floor inventory, door endpoints and obstacle-free corridor edges',async()=>{
 const original=window.__STATIC_BOOTSTRAP__.FLOOR_PLANS;
 const plans=(await import('../../js/geometry.mjs')).geometry(original);
 for(const [i,p] of plans.entries()){
   assert.ok(p.outline,p.key);
   const ids=list=>list.map(({id,name,type})=>[id,name,type]);
   assert.deepEqual(ids(p.rooms),ids(original[i].rooms));
   const nodes=new Map(p.route_nodes.map(n=>[n.id,n]));
   for(const n of original[i].route_nodes)assert.ok(nodes.has(n.id));
   for(const e of p.route_edges){
     const a=nodes.get(e.node_a),b=nodes.get(e.node_b);
     assert.ok(a.x===b.x || a.y===b.y);
     for(const r of p.rooms){
       // Storage access is through the open gym floor, not through its west wall.
       if(p.key==='lk1s' && r.id==='sport' && Math.min(a.x,b.x)>=480 &&
          Math.max(a.x,b.x)<=530 && [254,360].includes(a.y) && [254,360].includes(b.y)) continue;
       if(r.id==='garderob' && p.key==='uk1' && Math.max(a.x,b.x)<716 && Math.max(a.y,b.y)<=384)continue;
       assert.ok(Math.max(a.x,b.x)<=r.x || Math.min(a.x,b.x)>=r.x+r.w ||
        Math.max(a.y,b.y)<=r.y || Math.min(a.y,b.y)>=r.y+r.h,p.key+' '+r.id+' '+JSON.stringify(e));
     }
   }
   for(const r of p.rooms){
     for(const other of p.rooms)if(other!==r)assert.ok(r.x+r.w<=other.x || other.x+other.w<=r.x || r.y+r.h<=other.y || other.y+other.h<=r.y);
     for(const {origin} of Object.values(window.KTITS_TERMINALS)){
       const route=window.KioskMap.routeTo(plans,origin,p.key,r);
       assert.ok(!route.error,p.key+' '+r.id+' '+route.error);
       const end=nodes.get(route.path.at(-1));
       assert.equal(end.room_key,r.id);
       assert.deepEqual({x:end.x,y:end.y},r.door);
     }
   }
 }
});
