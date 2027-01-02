import { quality } from './terminal.js';
import { memo } from 'react';
import { useState } from './core.jsx';


const Deck = memo(function Deck({ plan, mini, choose }) {
  const shape = <svg viewBox="0 0 1240 720" aria-hidden="true">
    {plan.outline && <path d={plan.outline} fill="white" stroke="#528edb" strokeWidth="3" />}
    {plan.partitions?.map(d=><path key={d} d={d} fill="#e1e9f2"/>)}
    {plan.rooms.map(room => {
      const Shape = room.d ? 'path' : 'rect';
      return <Shape key={room.id} d={room.d} x={room.x} y={room.y} width={room.w}
      height={room.h} rx="4" fill={room.type === 'stairs' ? '#ffa62b' : room.type === 'aud' ? '#528edb' : '#9ad9e3'}
      stroke="white" strokeWidth="4" />; })}
  </svg>;
  return mini ? shape : <button onClick={() => choose(plan.key)}>{shape}<span>{plan.btn}</span></button>;
});

export function Building({ plans, mini = false, choose }) {
  const [spread, setSpread] = useState(78);
  const [turn, setTurn] = useState(-12);
  return <div className={mini ? 'model mini' : 'model'} style={{ '--yaw': turn+'deg' }}>
    <div className="campus">
      {['uk','lk','lk1s'].map(section => {
        const floors = plans.filter(p => p.key === 'lk1s' ? section === p.key : p.key.startsWith(section));
        if (!floors.length || (mini && section === 'lk1s')) return null;
        return <div key={section} className="wing">
          <div className="stack">
            {floors.map((plan,index) => <div key={plan.key} className="deck"
              style={{ '--level': (index-(floors.length-1)/2)*(mini ? 15 : spread/4)+'cqw' }}>
              <Deck plan={plan} choose={choose} mini={mini}/>
            </div>)}
          </div>
          {!mini && <strong>{{uk:'Учебный корпус',lk:'Лабораторный корпус',lk1s:'Спортзал'}[section]}</strong>}
        </div>;
      })}
    </div>
    {!mini && <div className="model-tools">
      <label>Раздвинуть этажи<input type="range" min="10" max="100" value={spread} onChange={e=>setSpread(+e.target.value)}/></label>
      <label>Поворот<input type="range" min="-45" max="45" value={turn} onChange={e=>setTurn(+e.target.value)}/></label>
      <small>Схема по планам · выберите этаж</small>
    </div>}
  </div>;
}

export function Preview({plans}) {
  return <Building plans={quality === 'low' ? plans.slice(0, 3) : plans} mini/>;
}
