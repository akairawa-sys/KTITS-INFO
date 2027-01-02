(function () {
  'use strict';

  function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
  }

  const T = { AUD: 'aud', SERVICE: 'service', STAIRS: 'stairs' };
  const NS = 'http://www.w3.org/2000/svg';

  const M = window.KioskMap = {
    floorPlans: [],
    onNavigate: () => {},
    onToast: () => {}
  };

  let root = null;
  let svg = null;
  let viewport = null;
  let roomCard = null;
  let searchInput = null;
  let searchDrop = null;
  let currentPlan = 'uk3';
  let selected = null;
  let route = null;
  let depth = false;
  let quality = 'low';
  const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

  // Project plan-space boxes with a symbolic height. No GPU loop while idle.
  let pitch = 38;
  function projectFloor(layers, rooms) {
    const angle = pitch * Math.PI / 180;
    const yaw = 0.115;
    const scale = 0.925;
    const cos = Math.cos(yaw) * scale;
    const sin = Math.sin(yaw) * scale;
    const tilt = Math.cos(angle);
    const matrix = new DOMMatrix([cos, sin * tilt, -sin, cos * tilt, 0, 0]);
    const height = 28 * Math.sin(angle) * scale;
    const offset = new DOMPoint(0, height).matrixTransform(matrix.inverse());
    const front = [];
    const side = [];
    for (const {x, y, w, h, corners} of rooms) {
      if (corners) {
        corners.forEach(([a,b],i)=>{
          const [u,v]=corners[(i+1)%corners.length];
          if (v>b || u<a) (v>b ? side : front).push(`M${a} ${b}L${u} ${v}l${offset.x} ${offset.y}L${a+offset.x} ${b+offset.y}Z`);
        });
        continue;
      }
      front.push(`M${x} ${y+h}h${w}l${offset.x} ${offset.y}h${-w}Z`);
      side.push(`M${x+w} ${y}v${h}l${offset.x} ${offset.y}v${-h}Z`);
    }
    for (const [parts, fill] of [[front, '#87a8c9'], [side, '#486d99']]) {
      layers.depth.appendChild(svgEl('path', { d: parts.join(' '), fill, 'pointer-events': 'none' }));
    }
    for (const layer of Object.values(layers)) {
      layer.setAttribute('transform', `translate(620 360) ${matrix} translate(-620 -360)`);
    }
  }
  let view = { x: 0, y: 0, k: 1 };
  let drag = null;
  let suppressClickUntil = 0;

  const $ = (selector) => root.querySelector(selector);
  const $$ = (selector) => Array.from(root.querySelectorAll(selector));

  const planByKey = key => M.floorPlans.find(plan => plan.key === key);
  const isLk = key => key.startsWith('lk');
  const corpusOf = key => isLk(key) ? 'lk' : 'uk';

  function svgEl(tag, attrs = {}) {
    const node = document.createElementNS(NS, tag);
    Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
    return node;
  }

  function roomsForPlan(key) {
    const plan = planByKey(key);
    return plan ? (plan.rooms || []).map(room => room.id.startsWith('pass-')
      ? { ...room, name: 'Тёплый переход' } : room) : [];
  }

  M.allRooms = function () {
    return M.floorPlans.flatMap(plan => roomsForPlan(plan.key)
      .filter(room => room.type !== T.STAIRS && room.id !== 'entrance')
      .map(room => ({ plan: plan.key, short: plan.short, room })));
  };

  M.findRoom = function (id) {
    const normalized = id === 'с/з' ? 'sport' : id;
    return M.allRooms().find(item => item.room.id === normalized) || null;
  };

  function applyView() {
    viewport.setAttribute('transform', `translate(${view.x},${view.y}) scale(${view.k})`);
    $('#zoomIn').disabled = view.k >= 3.5;
    $('#zoomOut').disabled = view.k <= 1;
  }

  function roomCenter(room) { return { x: room.x + room.w / 2, y: room.y + room.h / 2 }; }
  function entryPoint(room, from) {
    if (room.door) return room.door;
    const cx = room.x + room.w / 2;
    const cy = room.y + room.h / 2;
    const dx = cx - from.x;
    const dy = cy - from.y;
    let tmin = 0;
    let tmax = 1;
    [[room.x, room.x + room.w, dx, from.x], [room.y, room.y + room.h, dy, from.y]].forEach(([min, max, d, s]) => {
      if (d === 0) { if (s < min || s > max) tmax = -1; return; }
      let t1 = (min - s) / d;
      let t2 = (max - s) / d;
      if (t1 > t2) [t1, t2] = [t2, t1];
      tmin = Math.max(tmin, t1);
      tmax = Math.min(tmax, t2);
    });
    if (tmax < tmin || tmax <= 0) return from;
    const t = tmin > 0 ? tmin : 0;
    return { x: Math.round(from.x + dx * t), y: Math.round(from.y + dy * t) };
  }

  function shortName(room) {
    if (room.type === T.STAIRS) return 'лестница';
    if (room.id === 'entrance') return 'главный вход';
    return room.name.replace('Аудитория ', 'ауд. ').replace('Компьютерный класс', 'комп. класс');
  }

  function addLabel(group, room) {
    const center = roomCenter(room);
    if (room.type === T.STAIRS || room.id === 'wc-m' || room.id === 'wc-f') {
      const icon = room.type === T.STAIRS ? '#i-stairs' : `#i-${room.id}`;
      const size = Math.min(58, room.w * 0.58);
      group.appendChild(svgEl('use', {
        href: icon, x: center.x - size / 2, y: center.y - size / 2,
        width: size, height: size, class: 'plan-room__icon'
      }));
      return;
    }

    const label = room.label || (/^\d/.test(room.id) ? room.id : shortName(room));
    const numeric = /^\d/.test(label);
    const main = room.id === 'entrance' ? 'ВХОД' : (numeric ? label : room.name);
    const words = main.split(' ');
    const lines = [];
    if (!numeric && main.length > 12) {
      let line = '';
      words.forEach(word => {
        if ((line + ' ' + word).trim().length > 13 && line) { lines.push(line); line = word; }
        else line = (line + ' ' + word).trim();
      });
      if (line) lines.push(line);
    } else lines.push(main);

    let shown = lines.slice(0, 3);
    const joined = shown.join(' ');
    if (room.w < 76 && joined.length > 3 && joined.length < 10) {
      const vSize = Math.round(Math.max(12, Math.min(18, (room.h - 14) / joined.length * 1.5)));
      const vertical = svgEl('text', {
        x: center.x, y: center.y,
        class: 'plan-room__label',
        'dominant-baseline': 'middle',
        transform: `rotate(-90 ${center.x} ${center.y})`
      });
      vertical.style.fontSize = `${vSize}px`;
      vertical.textContent = joined;
      group.appendChild(vertical);
      return;
    }
    if (room.h < 110 && shown.length > 2) shown = shown.slice(0, 2);
    const maxLen = Math.max(...shown.map(item => item.length));
    const fontSize = Math.round(Math.max(11, Math.min(32, (room.h-4)/shown.length/1.3, (room.w - 10) / maxLen * 1.5)));
    const lineHeight = Math.round(fontSize * 1.25);
    const text = svgEl('text', {
      x: center.x,
      y: center.y - (shown.length - 1) * lineHeight * 0.5,
      class: 'plan-room__label',
      'dominant-baseline': 'middle'
    });
    text.style.fontSize = `${fontSize}px`;
    shown.forEach((line, index) => {
      const span = svgEl('tspan', { x: center.x, dy: index ? lineHeight : 0 });
      if (room.d && line.length*fontSize*0.68 > room.w-6) {
        span.setAttribute('textLength',room.w-6);
        span.setAttribute('lengthAdjust','spacingAndGlyphs');
      }
      span.textContent = line;
      text.appendChild(span);
    });
    group.appendChild(text);
  }

  function makeRouteGraph() {
    const nodes = new Map();
    const adjacent = new Map();
    M.floorPlans.forEach(plan => (plan.route_nodes || []).forEach(node => {
      nodes.set(node.id, { ...node, plan: plan.key });
      adjacent.set(node.id, new Map());
    }));
    const connect = (a, b) => {
      if (!nodes.has(a) || !nodes.has(b) || a === b) return;
      const left = nodes.get(a);
      const right = nodes.get(b);
      const kind = left.kind === 'stairs' ? 'stairs' : 'passage';
      const weight = left.plan === right.plan
        ? Math.hypot(left.x-right.x, left.y-right.y)
        : M.costs[kind];
      adjacent.get(a).set(b, weight);
      adjacent.get(b).set(a, weight);
    };
    M.floorPlans.forEach(plan => (plan.route_edges || []).forEach(edge => connect(edge.node_a, edge.node_b)));

    // Named landings retain the original graph even when rows are reordered.
    const landing = (plan, kind, key) => {
      const matches = [...nodes.values()].filter(n =>
        n.plan === plan && n.kind === kind && n.room_key === key);
      return matches.length === 1 ? matches[0].id : null;
    };
    for (const chain of M.connections) {
      let last = null;
      for (const stop of chain) {
        const id = landing(...stop);
        if (last !== null && id !== null) connect(last, id);
        last = id;
      }
    }
    return { nodes, adjacent };
  }

  M.costs = { stairs: 180, passage: 240 }; // Relative penalties in diagram units.
  M.connections = [
    ['uk1', 'uk2', 'uk3', 'uk4'].map(key => [key, 'stairs', 'stairs-w']),
    [['uk3', 'stairs', 'stairs-e'], ['uk4', 'stairs', 'stairs-e']],
    [['lk1', 'stairs', 'stairs-w'], ['lk2', 'stairs', 'stairs-e'], ['lk3', 'stairs', 'stairs-e']],
    [['uk1', 'passage', 'pass-lk'], ['lk1s', 'passage', 'pass-uk'], ['lk1', 'passage', 'pass-uk']]
  ];
  let reverse = false;
  let origin;
  M.routeTo = function (plans, start, plan, room) {
    const saved = [M.floorPlans, origin, graphCache];
    try {
      M.floorPlans = plans;
      origin = start;
      graphCache = null;
      return buildRoute(plan, room);
    } finally {
      [M.floorPlans, origin, graphCache] = saved;
    }
  };
  let graphCache;
  function routeGraph() {
    if (!graphCache) graphCache = makeRouteGraph();
    return graphCache;
  }

  function startNode() {
    const matches = [...routeGraph().nodes.values()].filter(n =>
      n.plan === origin.plan && n.kind === origin.kind && n.room_key === origin.key);
    return matches.length === 1 ? matches[0] : null;
  }

  let frame;
  function stopTour() {
    cancelAnimationFrame(frame);
    frame = null;
  }

  M.stopTour = stopTour;
  function followRoute() {
    stopTour();
    if (!route?.path.length) return;
    const points = route.path.map(id => routeGraph().nodes.get(id));
    const started = performance.now();
    function move(now) {
      const position = Math.min(points.length - 1, (now - started) / 700);
      const index = Math.floor(position);
      const from = points[index];
      const next = points[index + 1];
      const to = next?.plan === from.plan ? next : from;
      if (currentPlan !== from.plan) {
        drawFloor(from.plan, true);
        renderRoomCard();
      }
      const fraction = position - index;
      const focus = new DOMPoint(from.x + (to.x-from.x)*fraction, from.y + (to.y-from.y)*fraction);
      const layer = $('#layer-route');
      const projected = focus.matrixTransform(viewport.getCTM().inverse().multiply(layer.getCTM()));
      const k = 1.65;
      view = { x: 620 - projected.x*k, y: 360 - projected.y*k, k };
      applyView();
      if (next) frame = requestAnimationFrame(move);
      else frame = null;
    }
    frame = requestAnimationFrame(move);
  }

  function nearestRoomNode(planKey, room, nodes) {
    const center = roomCenter(room);
    const candidates = Array.from(nodes.values()).filter(node => node.plan === planKey);
    const linked = candidates.filter(node => node.room_key === room.id);
    const choices = linked.length ? linked : candidates;
    return choices.sort((a, b) => {
      const distanceA = (a.x - center.x) ** 2 + (a.y - center.y) ** 2;
      const distanceB = (b.x - center.x) ** 2 + (b.y - center.y) ** 2;
      return distanceA - distanceB || a.id - b.id;
    })[0] || null;
  }

  function routeSteps(path, nodes, room) {
    const steps = [origin.label];
    for (let index = 1; index < path.length; index += 1) {
      const from = nodes.get(path[index - 1]);
      const to = nodes.get(path[index]);
      if (from.plan === to.plan) continue;
      if (from.kind === 'stairs' || to.kind === 'stairs') {
        const label = from.room_key === 'stairs-w' || to.room_key === 'stairs-w' ? 'главная лестница' : 'лестница';
        if (!steps.includes(label)) steps.push(label);
      }
      if (from.kind === 'passage' && !steps.includes('Тёплый переход')) steps.push('Тёплый переход');
      const targetPlan = planByKey(to.plan);
      steps.push(/^\d/.test(targetPlan.btn) ? `${targetPlan.btn.charAt(0)} этаж${isLk(to.plan) ? ' ЛК' : ''}` : targetPlan.btn);
    }
    steps.push(shortName(room));
    return steps.join(' → ');
  }

  function buildRoute(planKey, room) {
    const base = { plan: planKey, room, path: [], floorKeys: [], steps: '', error: '' };
    const targetPlan = planByKey(planKey);
    if (!targetPlan || !(targetPlan.route_nodes || []).length) {
      return { ...base, error: 'Маршрутная сеть этажа пока не настроена' };
    }
    const graph = routeGraph();
    const start = startNode();
    const target = nearestRoomNode(planKey, room, graph.nodes);
    if (!start || !target) return { ...base, error: 'Маршрутная сеть этажа пока не настроена' };

    const previous = new Map([[start.id, null]]);
    const costs = new Map([[start.id, 0]]);
    const pending = new Set([start.id]);
    while (pending.size) {
      let id;
      for (const candidate of pending) {
        if (id === undefined || costs.get(candidate) < costs.get(id)) id = candidate;
      }
      if (id === target.id) break;
      pending.delete(id);
      for (const [next, weight] of graph.adjacent.get(id)) {
        const cost = costs.get(id) + weight;
        if (cost >= (costs.get(next) ?? Infinity)) continue;
        costs.set(next, cost);
        previous.set(next, id);
        pending.add(next);
      }
    }
    if (!previous.has(target.id)) {
      return { ...base, error: 'Маршрут до помещения не найден. Проверьте связи маршрутной сети.' };
    }
    const path = [];
    let current = target.id;
    while (current !== null) { path.unshift(current); current = previous.get(current); }
    return {
      ...base, path,
      floorKeys: Array.from(new Set(path.map(id => graph.nodes.get(id).plan))),
      steps: routeSteps(path, graph.nodes, room) + (target.room_key === room.id ? '' : ' · До ближайшей точки на плане')
    };
  }

  function drawRoute(key, layer) {
    if (!route || route.error || !route.path.length) return;
    const graph = routeGraph();
    let points = [];
    const flush = () => {
      if (points.length > 1) {
        layer.appendChild(svgEl('path', {
          d: points.map((point, index) => `${index ? 'L' : 'M'} ${point.x} ${point.y}`).join(' '),
          class: 'plan-route', 'aria-hidden': 'true'
        }));
      }
      points = [];
    };
    route.path.forEach(id => {
      const node = graph.nodes.get(id);
      if (node.plan !== key) { flush(); return; }
      points.push({ x: node.x, y: node.y });
    });
    if (key === route.plan && points.length) points.push(entryPoint(route.room, points[points.length - 1]));
    flush();
  }

  function renderFloorButtons() {
    const corpus = corpusOf(currentPlan);
    $$('.corpus-button').forEach(button => {
      const active = button.dataset.corpus === corpus;
      button.classList.toggle('is-on', active);
      button.setAttribute('aria-pressed', String(active));
    });
    const floorSwitch = $('#floorSwitch');
    floorSwitch.innerHTML = '';
    M.floorPlans.filter(plan => corpusOf(plan.key) === corpus).forEach(plan => {
      const button = document.createElement('button');
      button.className = 'floor-button';
      button.dataset.floor = plan.key;
      button.textContent = plan.btn;
      button.setAttribute('aria-label', plan.short);
      button.setAttribute('aria-pressed', String(plan.key === currentPlan));
      if (plan.key === currentPlan) button.classList.add('is-on');
      button.addEventListener('click', () => { drawFloor(plan.key, true); });
      floorSwitch.appendChild(button);
    });
  }

  function drawFloor(key, resetView = false) {
    M.onSelect?.();
    const corpusChanged = corpusOf(key) !== corpusOf(currentPlan);
    currentPlan = key;
    if (corpusChanged) renderFloorButtons();
    if (route && !route.error && !route.floorKeys.includes(key)) route = null;
    if (selected && resetView) renderRoomCard();
    if (resetView) view = { x: 0, y: 0, k: 1 };
    viewport.innerHTML = '';
    const plan = planByKey(key);
    $('#mapPlanTitle').textContent = plan.title.replace(' · ', ' — ').replace(/^(\d) этаж — (.*)$/, '$2 — $1 этаж');
    $$('.floor-button[data-floor]').forEach(button => {
      const active = button.dataset.floor === key;
      button.classList.toggle('is-on', active);
      button.setAttribute('aria-pressed', String(active));
    });

    const layers = {};
    ['underlay', 'walls', 'depth', 'rooms', 'labels', 'route', 'overlay'].forEach(name => {
      layers[name] = svgEl('g', { id: `layer-${name}` });
      viewport.appendChild(layers[name]);
    });
    if (plan.underlay_path) {
      const scale = Number(plan.underlay_scale) || 1;
      layers.underlay.appendChild(svgEl('image', {
        href: plan.underlay_path,
        x: (1240 - 1240 * scale) / 2, y: (720 - 720 * scale) / 2,
        width: 1240 * scale, height: 720 * scale,
        opacity: plan.underlay_opacity ?? 0.35,
        preserveAspectRatio: 'xMidYMid meet', 'aria-hidden': 'true'
      }));
    }
    if (plan.outline) {
      layers.walls.appendChild(svgEl('path',{d:plan.outline,class:'plan-wall'}));
      layers.walls.appendChild(svgEl('path',{d:plan.hall,class:'plan-corridor'}));
      for (const d of plan.partitions) layers.walls.appendChild(svgEl('path',{d,class:'plan-room__shape'}));
    } else {
    const wall = svgEl('rect', { x: 20, y: 20, width: 1200, height: 680, rx: 6, class: 'plan-wall' });
    if (plan.underlay_path) wall.setAttribute('fill', 'none');
    layers.walls.appendChild(wall);
    if (key === 'uk1') {
      layers.walls.appendChild(svgEl('path', {
        d: 'M 30 270 H 290 V 170 H 760 V 30 H 840 V 170 H 1200 V 550 H 290 V 650 H 30 Z',
        fill: 'none',
        class: 'plan-wall'
      }));
    }
    if (key !== 'uk1') {
      layers.walls.appendChild(svgEl('rect', { x: 40, y: 310, width: 1160, height: 120, class: 'plan-corridor' }));
    }

    }
    roomsForPlan(key).forEach(room => {
      const isSelected = selected && selected.plan === key && selected.room.id === room.id;
      const className = `plan-room${room.type === T.SERVICE ? ' plan-room--service' : ''}${room.type === T.STAIRS ? ' plan-room--stairs' : ''}${isSelected ? ' plan-room--selected' : ''}`;
      const group = svgEl('g', {
        class: className, role: 'button', tabindex: '0',
        'aria-label': `${room.name}, ${plan.short}`,
        'aria-pressed': String(Boolean(isSelected))
      });
      group.appendChild(svgEl(room.d ? 'path' : 'rect', { ...(room.d ? {d:room.d} : {}), x: room.x, y: room.y, width: room.w, height: room.h, rx: 4, class: 'plan-room__shape' }));
      if (room.door) {
        const {x,y}=room.door;
        const vertical=x===room.x || x===room.x+room.w;
        group.appendChild(svgEl('path',{d:vertical ? `M${x} ${y-5}v10` : `M${x-5} ${y}h10`,stroke:'var(--color-map)','stroke-width':4}));
      }
      const labelGroup = svgEl('g', { class: className, 'aria-hidden': 'true' });
      addLabel(labelGroup, room);
      layers.labels.appendChild(labelGroup);
      group.addEventListener('click', event => {
        event.stopPropagation();
        if (Date.now() < suppressClickUntil) return;
        selectRoom(key, room);
      });
      group.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); selectRoom(key, room); }
      });
      layers.rooms.appendChild(group);
    });

    if (depth) projectFloor(layers, roomsForPlan(key));
    if (reverse) {
      for (const layer of Object.values(layers)) {
        layer.setAttribute('transform', 'rotate(180 620 360) ' + (layer.getAttribute('transform') || ''));
      }
      [...layers.labels.children].forEach((label, index) => {
        const center = roomCenter(roomsForPlan(key)[index]);
        label.setAttribute('transform', `rotate(180 ${center.x} ${center.y})`);
      });
    }
    if (resetView && !reduced() && quality === 'high') {
      svg.getAnimations().forEach(animation => animation.cancel());
      svg.animate([{ opacity: 0.45, transform: 'translateY(12px)' }, { opacity: 1, transform: 'none' }], 230);
    }
    drawRoute(key, layers.route);
    if (key === origin.plan) {
      const point = startNode();
      if (point) {
        layers.overlay.appendChild(svgEl('circle', { cx: point.x, cy: point.y, r: 14, class: 'plan-you' }));
        const label = svgEl('text', { x: point.x, y: point.y + 37, class: 'plan-you-label' });
        if (reverse) label.setAttribute('transform', `rotate(180 ${point.x} ${point.y+37})`);
        label.textContent = 'ВЫ ЗДЕСЬ';
        layers.overlay.appendChild(label);
      }
    }
    applyView();
  }

  function renderRoomCard() {
    if (!selected) {
      roomCard.innerHTML = '<p class="room-card__empty">Найдите аудиторию через поиск<br>или коснитесь помещения на схеме</p>';
      return;
    }
    const { room, plan } = selected;
    const planData = planByKey(plan);
    const type = room.type === T.AUD ? 'Учебная аудитория' : room.type === T.STAIRS ? 'Лестничная клетка' : 'Служба / помещение';
    const routeMatches = route && route.plan === plan && route.room.id === room.id;
    let routeHtml = '';
    if (routeMatches && route.error) {
      routeHtml = `<p class="room-card__route">${escapeHtml(route.error)}</p>`;
    } else if (routeMatches) {
      const floors = route.floorKeys;
      const index = Math.max(0, floors.indexOf(currentPlan));
      const next = floors[index + 1];
      const instruction = next
        ? (isLk(next) !== isLk(floors[index]) || next === 'lk1s' || floors[index] === 'lk1s'
          ? 'Через переход' : 'По лестнице') + ' → ' + planByKey(next).short
        : route.steps.split(' → ').pop();
      const step = (key, text) => `<button class="btn btn--ghost" ${key ? 'data-route-floor="'+escapeHtml(key)+'"' : 'disabled'}>${text}</button>`;
      roomCard.innerHTML = `<div class="directions">
        <strong>${index+1}/${floors.length} · ${escapeHtml(planByKey(floors[index]).short)}</strong>
        <div class="room-card__route">${escapeHtml(instruction)}</div>
        <div>${step(floors[index-1], 'Назад')}${step(next, 'Далее')}
        ${reduced() ? '' : '<button id="tour" class="btn btn--primary">Показать путь</button>'}
        <button id="clearRoomButton" class="btn btn--ghost">Сбросить</button></div></div>`;
      $('#tour')?.addEventListener('click', followRoute);
      $('#clearRoomButton').addEventListener('click', clearRoom);
      roomCard.querySelectorAll('[data-route-floor]').forEach(button => {
        button.onclick = () => drawFloor(button.dataset.routeFloor, true);
      });
      return;
    }
    roomCard.innerHTML = `
      <div class="room-card__num">${escapeHtml(room.id === 'entrance' ? 'ВХОД' : (room.label || (/^\d/.test(room.id) ? room.id : shortName(room))))}</div>
      <div class="room-card__name">${escapeHtml(room.name)}</div>
      <div class="room-card__type">${type} · ${escapeHtml(planData.short)}</div>
      <div class="room-card__buttons">
        <button class="btn btn--primary" id="routeButton">Проложить маршрут</button>
        <button class="btn btn--ghost" id="clearRoomButton">Сбросить</button>
      </div>
      ${routeHtml}`;
    $('#routeButton').addEventListener('click', () => {
      route = buildRoute(plan, room);
      if (route.error) renderRoomCard();
      else drawFloor(route.floorKeys[0], true);
    });
    $('#clearRoomButton').addEventListener('click', clearRoom);
  }

  function clearRoom() {
    selected = null;
    route = null;
    searchInput.value = '';
    drawFloor(currentPlan);
    renderRoomCard();
  }

  function selectRoom(plan, room) {
    if (route && (route.plan !== plan || route.room.id !== room.id)) route = null;
    selected = { plan, room };
    if (currentPlan !== plan) {
      drawFloor(plan, true);
    } else {
      drawFloor(plan);
    }
    renderRoomCard();
    $('#mapHint').classList.add('is-off');
  }

  M.goToRoom = function (id) {
    const found = M.findRoom(id);
    if (!found) { M.onToast('Это помещение пока не отмечено на схеме'); return false; }
    M.onNavigate('map');
    searchInput.value = shortName(found.room);
    selectRoom(found.plan, found.room);
    return true;
  };

  function closeSearch() { searchDrop.hidden = true; searchInput.setAttribute('aria-expanded', 'false'); }
  function renderSearch() {
    const query = searchInput.value.trim().toLocaleLowerCase('ru');
    if (!query) { closeSearch(); return; }
    const found = M.allRooms().filter(item =>
      item.room.id.toLocaleLowerCase('ru').includes(query) || (item.room.label || '').toLocaleLowerCase('ru').includes(query) || item.room.name.toLocaleLowerCase('ru').includes(query)
    ).slice(0, 8);
    searchDrop.innerHTML = found.length ? found.map(item => `
      <button class="autocomplete__item" role="option" data-plan="${escapeHtml(item.plan)}" data-room="${escapeHtml(item.room.id)}">
        <span>${escapeHtml(item.room.name)}</span><small>${escapeHtml(item.short)}</small>
      </button>`).join('') : '<p class="autocomplete__empty">Ничего не найдено. Проверьте номер или название.</p>';
    searchDrop.hidden = false;
    searchInput.setAttribute('aria-expanded', 'true');
    $$('.autocomplete__item', searchDrop).forEach(button => {
      const choose = () => {
        const room = roomsForPlan(button.dataset.plan).find(item => item.id === button.dataset.room);
        searchInput.value = room.label || (/^\d/.test(room.id) ? room.id : shortName(room));
        closeSearch();
        selectRoom(button.dataset.plan, room);
      };
      button.addEventListener('pointerdown', event => { event.preventDefault(); choose(); });
      button.addEventListener('click', choose);
    });
  }

  function svgPoint(clientX, clientY) {
    const rect = svg.getBoundingClientRect();
    const scale = Math.min(rect.width / 1240, rect.height / 720);
    const offsetX = (rect.width - 1240 * scale) / 2;
    const offsetY = (rect.height - 720 * scale) / 2;
    return { x: (clientX - rect.left - offsetX) / scale, y: (clientY - rect.top - offsetY) / scale };
  }

  function zoomBy(factor, clientX, clientY) {
    const next = Math.min(3.5, Math.max(1, view.k * factor));
    if (next === view.k) return;
    const rect = svg.getBoundingClientRect();
    const point = svgPoint(clientX ?? rect.left + rect.width / 2, clientY ?? rect.top + rect.height / 2);
    view.x = point.x - (point.x - view.x) * (next / view.k);
    view.y = point.y - (point.y - view.y) * (next / view.k);
    view.k = next;
    applyView();
  }

  M.destroy = function () {
    stopTour();
    M.onSelect = null;
    graphCache = null;
    listeners?.abort();
    listeners = null;
    root = svg = viewport = roomCard = searchInput = searchDrop = null;
    drag = selected = route = null;
  };

  let listeners;
  M.init = function (options) {
    M.destroy();
    listeners = new AbortController();
    const listen = (element, type, fn, options) =>
      element.addEventListener(type, fn, { ...options, signal: listeners.signal });
    root = options.root;
    M.onSelect = options.onSelect;
    M.openFloor = key => drawFloor(key, true);
    reverse = Boolean(options.reverse);
    origin = options.origin || { plan: 'uk1', kind: 'entrance', key: 'entrance', label: 'Главный вход' };
    currentPlan = origin.plan;
    for (const event of ['pointerdown', 'keydown', 'wheel']) listen(root, event, stopTour, { capture: true });
    M.floorPlans = options.floorPlans || [];
    M.onNavigate = options.onNavigate || (() => {});
    M.onToast = options.onToast || (() => {});

    svg = $('#mapSvg');
    quality = options.quality || (navigator.hardwareConcurrency >= 6 ? 'high' : 'low');
    depth = quality === 'high';
    root.dataset.quality = quality;
    const tilt = $('#tilt');
    pitch = 38;
    tilt.hidden = !depth;
    listen(tilt, 'click', () => {
      pitch = pitch === 38 ? 55 : pitch === 55 ? 24 : 38;
      drawFloor(currentPlan);
    });
    const toggle = $('#depth');
    toggle.setAttribute('aria-pressed', String(depth));
    listen(toggle, 'click', () => {
      depth = !depth;
      tilt.hidden = !depth;
      toggle.setAttribute('aria-pressed', String(depth));
      drawFloor(currentPlan, true);
    });
    viewport = $('#mapViewport');
    roomCard = $('#roomCard');
    searchInput = $('#mapSearch');
    searchDrop = $('#mapSearchDrop');

    const corpusSwitch = $('#corpusSwitch');
    if (corpusSwitch) {
      corpusSwitch.innerHTML = '';
      [['uk', 'Учебный корпус'], ['lk', 'Лабораторный корпус']].forEach(([corpus, label]) => {
      const button = document.createElement('button');
      button.className = 'floor-button corpus-button';
      button.dataset.corpus = corpus;
      button.textContent = label;
      button.setAttribute('aria-pressed', 'false');
      button.addEventListener('click', () => {
        if (corpusOf(currentPlan) === corpus) return;
        const first = M.floorPlans.find(plan => corpusOf(plan.key) === corpus);
        if (first) drawFloor(first.key, true);
      });
      corpusSwitch.appendChild(button);
      });
    }
    renderFloorButtons();
    listen(searchInput, 'input', renderSearch);
    listen(searchInput, 'focus', () => { if (searchInput.value) renderSearch(); });
    listen(searchInput, 'keydown', event => {
      if (event.key === 'Escape') closeSearch();
      if (event.key === 'ArrowDown' && !searchDrop.hidden) {
        event.preventDefault();
        root.querySelector('.autocomplete__item', searchDrop)?.focus();
      }
    });
    listen(searchDrop, 'keydown', event => {
      const items = $$('.autocomplete__item', searchDrop);
      const index = items.indexOf(document.activeElement);
      if (event.key === 'ArrowDown') { event.preventDefault(); items[Math.min(index + 1, items.length - 1)]?.focus(); }
      if (event.key === 'ArrowUp') { event.preventDefault(); index <= 0 ? searchInput.focus() : items[index - 1]?.focus(); }
      if (event.key === 'Escape') { closeSearch(); searchInput.focus(); }
    });
    listen(document, 'click', event => { if (!event.target.closest('.map-search-wrap') && !event.target.closest('.vkb')) closeSearch(); });

    listen($('#zoomIn'), 'click', () => zoomBy(1.35));
    listen($('#zoomOut'), 'click', () => zoomBy(1 / 1.35));
    listen($('#zoomReset'), 'click', () => { view = { x: 0, y: 0, k: 1 }; applyView(); });
    listen(svg, 'wheel', event => {
      event.preventDefault();
      zoomBy(event.deltaY < 0 ? 1.15 : 1 / 1.15, event.clientX, event.clientY);
    }, { passive: false });
    const fingers = new Map();
    const distance = () => {
      const [a, b] = fingers.values();
      return Math.hypot(a.x - b.x, a.y - b.y);
    };
    listen(svg, 'pointerdown', event => {
      fingers.set(event.pointerId, { x: event.clientX, y: event.clientY });
      drag = { x: event.clientX, y: event.clientY, vx: view.x, vy: view.y, moved: false };
      event.target.setPointerCapture(event.pointerId);
      svg.classList.add('is-drag');
    });
    listen(svg, 'pointermove', event => {
      if (!drag || !fingers.has(event.pointerId)) return;
      if (fingers.size === 2) {
        const before = distance();
        fingers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        const [a, b] = fingers.values();
        if (before) zoomBy(distance() / before, (a.x+b.x)/2, (a.y+b.y)/2);
        drag.moved = true;
        return;
      }
      fingers.set(event.pointerId, { x: event.clientX, y: event.clientY });
      const rect = svg.getBoundingClientRect();
      const scale = Math.min(rect.width / 1240, rect.height / 720);
      if (Math.abs(event.clientX - drag.x) + Math.abs(event.clientY - drag.y) > 8) drag.moved = true;
      view.x = drag.vx + (event.clientX - drag.x) / scale;
      view.y = drag.vy + (event.clientY - drag.y) / scale;
      applyView();
    });
    const endDrag = event => {
      fingers.delete(event.pointerId);
      if (drag?.moved) suppressClickUntil = Date.now() + 180;
      drag = null;
      svg.classList.remove('is-drag');
    };
    listen(svg, 'pointerup', endDrag);
    listen(svg, 'pointercancel', endDrag);

    if (!planByKey(currentPlan) && M.floorPlans.length) currentPlan = M.floorPlans[0].key;
    if (M.floorPlans.length) drawFloor(currentPlan, true);
    else $('#mapPlanTitle').textContent = 'Планы временно недоступны';
    renderRoomCard();
  };
})();
