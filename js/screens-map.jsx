import { Building } from './building.jsx';
import { useState, useContext, useEffect, useRef, Icon, DataContext, UIContext } from './core.jsx';

import { terminal, quality } from './terminal.js';

export function MapScreen() {
  const [overview, show] = useState(false);
  const data = useContext(DataContext);
  const { navigate, toast } = useContext(UIContext);
  const rootRef = useRef(null);

  useEffect(() => {
    window.KioskMap.init({
      onSelect: () => show(false),
      root: rootRef.current,
      quality,
      reverse: terminal.reverse,
      origin: terminal.origin,
      floorPlans: data.FLOOR_PLANS,
      onNavigate: () => navigate('/map'),
      onToast: toast
    });
    if (window.__kioskPendingRoom) {
      const pending = window.__kioskPendingRoom;
      window.__kioskPendingRoom = null;
      window.KioskMap.goToRoom(pending);
    }
    return () => window.KioskMap.destroy?.();
  }, [data.FLOOR_PLANS, navigate, toast]);

  return (
    <section className="screen screen--map is-active" aria-labelledby="mapTitle" ref={rootRef}>
      <div className="map-controls">
        <div className="page-heading">
          <div>
            <h2 id="mapTitle">Карта техникума</h2>
            <p id="mapPlanTitle">Учебный корпус — 3 этаж</p>
          </div>
          <button className="btn btn--dark back-button" onClick={() => navigate('/')}>
            <Icon name="arrow-left" />На главную
          </button>
        </div>
        <div className="autocomplete map-search-wrap">
          <label className="sr-only" htmlFor="mapSearch">Поиск помещения</label>
          <input className="field search-field" type="search" id="mapSearch"
            placeholder="Номер или название: 305, столовая…" autoComplete="off" aria-autocomplete="list"
            aria-controls="mapSearchDrop" />
          <div className="autocomplete__drop" id="mapSearchDrop" role="listbox" hidden></div>
        </div>
        <button className="btn btn--ghost overview-toggle" onClick={() => { window.KioskMap.stopTour(); show(!overview); }}>{overview ? 'К плану этажа' : 'Обзор здания'}</button>
        <div className="corpus-switch"  id="corpusSwitch" aria-label="Выбор корпуса"></div>
        <div className="floor-switch" id="floorSwitch" aria-label="Выбор этажа"></div>
        <div className="room-card" id="roomCard" aria-live="polite">
          <p className="room-card__empty">Найдите аудиторию через поиск<br />или коснитесь помещения на схеме</p>
        </div>
      </div>
      <div className="map-area">
        {overview && <Building plans={data.FLOOR_PLANS} choose={key => {
          window.KioskMap.openFloor(key);
          show(false);
        }}/>}
        <svg id="mapSvg" viewBox="0 0 1240 720" preserveAspectRatio="xMidYMid meet" role="group"
          aria-label="Интерактивная схема этажа">
          <g id="mapViewport"></g>
        </svg>
        <div className="map-zoom" aria-label="Управление масштабом карты">
          <div className="map-zoom__row">
            <button id="depth" aria-label="Объёмный вид" aria-pressed="false">3D</button>
            <button id="zoomReset" aria-label="Сбросить масштаб"><Icon name="reset" /></button>
            <button id="zoomIn" aria-label="Приблизить"><Icon name="plus" /></button>
          </div>
          <button id="tilt" aria-label="Изменить наклон карты">Угол</button>
          <button id="zoomOut" aria-label="Отдалить"><Icon name="minus" /></button>
        </div>
        <p className="map-hint" id="mapHint">Коснитесь помещения или потяните схему</p>
      </div>
    </section>
  );
}
