// Coordinates are diagram units. Rows follow rectified facade and stair landmarks.
// Each row item is [room key, right partition, opening]. Null keys reserve unassigned bays.
const layouts = {
  lk1s: {
    // Photo 7. Storage opens to the gym. Passage symbol retained at west threshold.
    top:178,bottom:542,gap:36,
    hall:'M40 324H480V396H40Z',
    up:[['trainers',191,86],['vent',264,227]],
    down:[['pe-head',112,91],['pe-staff',185,149],['changing-f',330,211],['changing-m',480,408]],
    boxes:[['inventory',264,178,480,324,480,254],['sport',480,178,1200,542,480,360],
      ['pass-uk',40,324,78,396,78,360]],
    branches:{inventory:[[480,360],[530,360],[530,254]]}
  },
  lk3: {
    // Photo 6. Align stair shafts with photo 8. East end outside frame.
    top:255,bottom:465,gap:21,
    up:[[null,85],[1317,254,214],[1315,297,272],[1313,464,314],[1311,501,478],
      [null,543],[1307,707,646],[1305,870,786],['stairs-e',913,892],
      [1303,1074,983],[1301,1200,1164]],
    down:[['stairs-w',85,61],[1318,247,114],[1316,421,319],[1314,543,510],
      [1312,707,578],[1310,783,731],['wc-m',826,791],['wc-f',870,851],
      [1304,999,920],[1302,1200,1021]]
  },
  lk2: {
    // Photo 8. Combined centre spans both visible bays.
    top:255,bottom:465,gap:21,
    up:[[1219,85,62],[null,126],[1217,298,191],[1215,469,314],[1213,503,483],
      [null,542],[1211,625,564],['1207-1209',824,651],[null,870],
      ['stairs-e',913,892],[1203,1074,942],[1201,1200,1096]],
    down:[['stairs-w',85,61],[1220,244,154],[1218,416,347],[1216,542,511],
      [1214,587,571],[1212,625,607],[1210,783,731],['wc-m',826,791],
      ['wc-f',870,851],[1204,953,918],[1202,1123,1044],[null,1200]]
  },
  lk1: {
    // Photo 5. Right crop; preserve eastern landing. Combined medical suite.
    top:232,bottom:488,gap:25,
    outline:'M40 232H1200V488H195V544H40Z',
    up:[[null,153],['wc-prep',256,187],['med-procedure',405,331],[1120,556,496],
      [1122,699,590],[1124,906,727],[1126,1109,965],['stairs-e',1200,1164]],
    down:[['pass-uk',92,68],['stairs-w',149,120],[null,255],[1117,405,318],
      [1119,504,420],[1121,556,534],[null,605],['1125-1127',860,630],[1129,1200,884]]
  },
  uk4: {
    outline:'M40 270H310V242H378V270H1200V450H40Z',gap:16,
    // Photo 1. East landing continues outside frame, aligned with floor 3.
    up:[[426,142,127],[424,210,197],[422,242,222],['wc-m',274,256],['wc-f',310,289],
      ['stairs-w',378,344,28],[416,478,461],[414,578,556],[null,608],[410,746,729],
      [408,850,829],[406,918,861],[404,1021,1009],[402,1158,1146],['stairs-e',1200,1180]],
    down:[[null,74],[425,178,92],[423,310,259],[null,378],[419,478,400],
      [417,578,492],[null,640],[413,785,732],[411,850,827],[409,884,866],
      [407,951,898],[405,1021,1004],[403,1056,1035],[401,1200,1148]]
  },
  uk3: {
    outline:'M40 270H310V242H378V270H1200V450H40Z',gap:16,
    // Photo 2. Left crop aligned on west staircase and toilet block.
    up:[[324,139,120],[322,242,224],['wc-m',274,256],['wc-f',310,289],
      ['stairs-w',378,344,28],[null,480],[314,581,560],[null,615],[310,716,696],
      [308,850,830],[null,918],[304,1055,1036],[302,1158,1141],['stairs-e',1200,1180]],
    down:[[null,58],[321,242,118],[319,310,285],[null,378],[315,510,392],
      [313,581,530],[311,716,605],[309,850,730],[307,918,870],[305,1055,940],
      [null,1090],[301,1200,1103]]
  },
  uk2: {
    outline:'M40 270H310V242H378V270H1200V450H40Z',gap:16,
    // Photo 4. 231 remains in the unnumbered legacy bay. Museum cropped at right.
    up:[[232,76,71],[230,110,89],[231,176,132],[null,210],[222,244,226],
      ['wc-m',272,257],['wc-f',310,289],['stairs-w',378,344,28],[null,475],
      [214,548,530],[212,582,562],[null,616],[208,685,677],[206,718,704],
      [204,751,727],[202,856,839],[null,930]],
    down:[[null,140],[227,174,157],[225,208,190],[223,242,224],[221,310,254],
      [null,410],[215,475,458],[213,582,558],[211,649,644],[209,685,667],
      [207,751,691],[205,856,769],[203,896,877],[null,1200]],
    boxes:[['museum',930,270,1200,344,956,344]]
  },
  uk1: {
    outline:'M40 311H114V291H150V311H298V287H500V267H554V287H680V202H795V287H1200V435H610V450H550V435H295V462H40Z',
    hall:'M295 366H500V356H555V287H680V202H707V343H1180V366H660V408H550V430H295Z',
    // Retain original conf / white / lib associations despite conflicting wall signs.
    boxes:[
      ['conf',40,311,295,462,295,387],
      ['stolovaya',298,287,404,366,382,366],
      ['stairs-w',500,267,554,356,527,356],
      ['pass-lk',680,202,707,287,694,287],
      ['entrance',550,408,610,450,582,408],
      ['garderob',660,343,816,435,698,384,[[660,384],[716,384],[716,343],[816,343],[816,435],[660,435]]],
      ['white',816,343,926,435,836,343],
      ['lib',926,343,1140,435,952,343]
    ],
    spine:[[295,387],[382,387],[527,387],[582,387],[635,387],[635,315],[694,315],[836,315],[952,315]],
    branches:{conf:[[295,387]],stolovaya:[[382,387]],entrance:[[582,387]],'pass-lk':[[694,315]],
      white:[[836,315]],lib:[[952,315]],garderob:[[694,315],[698,315]],'stairs-w':[[527,387]]}
  },
};

function trace(points) {
  return 'M'+points.map(pair=>pair.join(' ')).join('L')+'Z';
}

function reconstruct(plan) {
  const spec = layouts[plan.key];
  if (!spec || plan.underlay_path || !plan.rooms?.length || !plan.route_nodes?.length) return plan;
  const {left=40,right=1200,top=270,bottom=450,gap=18} = spec;
  const north=360-gap, south=360+gap;
  const boxes = [...(spec.boxes || [])];
  const partitions=[];
  for (const [row,y,end,doorY] of [[spec.up,top,north,north],[spec.down,south,bottom,south]]) {
    let x=left;
    for (const [id,to,door,extension=0] of row || []) {
      if (id) boxes.push([String(id),x,y-extension,to,end,door,doorY]);
      else partitions.push(trace([[x,y],[to,y],[to,end],[x,end]]));
      x=to;
    }
  }
  // An unfamiliar inventory remains on its server-provided plan and graph.
  const source=new Map(plan.rooms.map(r=>[r.id,r]));
  if (boxes.length!==source.size || boxes.some(([id])=>!source.has(id))) return plan;
  const shapes=new Map(boxes.map(([id,x,y,x2,y2,dx,dy,vertices])=>{
    const corners=vertices || [[x,y],[x2,y],[x2,y2],[x,y2]];
    return [id,{...source.get(id),x,y,w:x2-x,h:y2-y,door:{x:dx,y:dy},corners,d:trace(corners)}];
  }));
  const rooms=plan.rooms.map(r=>shapes.get(r.id));
  const route_nodes=[], route_edges=[], junctions=new Map();
  const link=(a,b)=>{if(a!==b)route_edges.push({node_a:a,node_b:b});};
  function junction([x,y]) {
    const id=plan.key+'@'+x+','+y;
    if (!junctions.has(id)) {
      junctions.set(id,{id,x,y,kind:'corridor'});
      route_nodes.push(junctions.get(id));
    }
    return id;
  }
  const approaches=rooms.map(r=>spec.branches?.[r.id] || [[r.door.x,360]]);
  const spine=spec.spine || [...new Set(approaches.map(a=>a[0][0]))].sort((a,b)=>a-b).map(x=>[x,360]);
  const chain=points=>points.map(junction).reduce((a,b)=>{link(a,b);return b;});
  chain(spine);
  const used=new Set();
  rooms.forEach((room,i)=>{
    const old=plan.route_nodes.find(n=>n.room_key===room.id);
    const id=old?.id ?? plan.key+'/'+room.id;
    used.add(id);
    route_nodes.push({...old,id,kind:old?.kind || 'corridor',room_key:room.id,...room.door});
    link(chain(approaches[i]),id);
  });
  // Keep unbound legacy waypoints as aliases on the closest corridor junction.
  for(const node of plan.route_nodes) if(!used.has(node.id)){
    const near=[...junctions.values()].sort((a,b)=>Math.abs(a.x-node.x)-Math.abs(b.x-node.x))[0];
    route_nodes.push({...node,x:near.x,y:near.y});
    link(near.id,node.id);
  }
  return {...plan,rooms,route_nodes,route_edges,partitions,
    outline:spec.outline || trace([[left,top],[right,top],[right,bottom],[left,bottom]]),
    hall:spec.hall || trace([[left,north],[right,north],[right,south],[left,south]])};
}

const cache=new WeakMap();
export function geometry(plans) {
  if (!Array.isArray(plans)) return plans;
  if (!cache.has(plans)) cache.set(plans,plans.map(reconstruct));
  return cache.get(plans);
}
