import { useState, useEffect, useRef, useCallback, useContext, Icon, UIContext, DataContext, useParams } from './core.jsx';
import { createPortal } from 'react-dom';
import { PageHeading } from './screens-home.jsx';

const EVENT_STATUS_LABELS = {
  scheduled: 'Запланировано',
  postponed: 'Перенесено',
  cancelled: 'Отменено',
  completed: 'Завершено',
};

const CARD_SLIDE_MS = 4500;
const SWIPE_MIN_PX = 48;

function wrapIndex(index, total) {
  return total > 0 ? ((index % total) + total) % total : 0;
}

function itemPhotos(item) {
  if (!item) return [];
  if (Array.isArray(item.images)) return item.images.filter(src => typeof src === 'string' && src !== '');
  return item.image ? [item.image] : [];
}

function sourceUrl(...values) {
  for (const value of values) {
    if (!value) continue;
    try {
      const url = new URL(value);
      if (url.protocol === 'http:' || url.protocol === 'https:') return url.href;
    } catch {}
  }
  return '';
}

function SourceLink({ item }) {
  const url = sourceUrl(item.original_url, item.source_url);
  return url ? <a className="source-link" href={url} target="_blank" rel="noopener noreferrer">Источник</a> : null;
}

function SourceDetails({ item }) {
  const url = sourceUrl(item.original_url, item.source_url);
  if (!item.source_name && !url) return null;
  return (
    <div className="dialog-source">
      {item.source_name ? <span>{item.source_name}</span> : null}
      <SourceLink item={item} />
    </div>
  );
}

function eventDateRange(event) {
  const start = `${event.d} ${event.m}`;
  if (!event.event_end_date || event.event_end_date === event.date) return start;
  const end = new Date(`${event.event_end_date}T12:00:00`);
  if (Number.isNaN(end.getTime())) return start;
  return `${start} — ${new Intl.DateTimeFormat('ru-RU', { day: 'numeric', month: 'long' }).format(end)}`;
}

function PostDialog({ metaTag, metaTime, title, children, onClose }) {
  return (
    <div className="dialog-overlay" onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <div className="content-dialog" role="dialog" aria-modal="true" aria-labelledby="dialogTitle">
        <button className="dialog-close" aria-label="Закрыть" onClick={onClose} autoFocus>
          <Icon name="close" />
        </button>
        <div className="dialog-meta">
          <span className="dialog-tag">{metaTag}</span>
          {metaTime ? <time>{metaTime}</time> : null}
        </div>
        <h2 id="dialogTitle">{title}</h2>
        {children}
      </div>
    </div>
  );
}

function PhotoLightbox({ photos, initialIndex = 0, onIndexChange, onClose, title }) {
  const total = photos.length;
  const [index, setIndex] = useState(() => wrapIndex(initialIndex, total));
  const dragRef = useRef(null);
  const suppressClickUntil = useRef(0);

  const go = useCallback((target) => {
    if (!total) return;
    const next = wrapIndex(target, total);
    setIndex(next);
    if (onIndexChange) onIndexChange(next);
  }, [total, onIndexChange]);

  useEffect(() => {
    const onKey = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        onClose();
      } else if (event.key === 'ArrowLeft' && total > 1) {
        event.preventDefault();
        go(index - 1);
      } else if (event.key === 'ArrowRight' && total > 1) {
        event.preventDefault();
        go(index + 1);
      }
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [index, total, go, onClose]);

  if (!total) return null;
  const current = wrapIndex(index, total);
  const kioskRoot = document.getElementById('kiosk');
  if (!kioskRoot) return null;

  const onPointerDown = (event) => {
    if (event.target.closest('button')) return;
    if (event.pointerType === 'mouse' && event.button !== 0) return;
    dragRef.current = { x: event.clientX, y: event.clientY, id: event.pointerId };
    try { event.currentTarget.setPointerCapture(event.pointerId); } catch {}
  };

  const onPointerUp = (event) => {
    const start = dragRef.current;
    dragRef.current = null;
    if (!start) return;
    const dx = event.clientX - start.x;
    const dy = event.clientY - start.y;
    if (total > 1 && Math.abs(dx) >= SWIPE_MIN_PX && Math.abs(dx) > Math.abs(dy)) {
      suppressClickUntil.current = Date.now() + 300;
      go(dx < 0 ? current + 1 : current - 1);
    }
  };

  const onBackdropClick = (event) => {
    if (Date.now() < suppressClickUntil.current) return;
    if (event.target === event.currentTarget || (event.target.dataset && event.target.dataset.lightboxBg === 'true')) onClose();
  };

  return createPortal(
    <div className="photo-lightbox" role="dialog" aria-modal="true" aria-label={title ? `${title} — просмотр фотографий` : 'Просмотр фотографий'} onClick={onBackdropClick} data-lightbox-bg="true">
      <div className="photo-lightbox__bar" data-lightbox-bg="true">
        <div className="photo-lightbox__meta">
          {total > 1 ? <span className="photo-lightbox__counter">{current + 1} / {total}</span> : null}
          {title ? <span className="photo-lightbox__title">{title}</span> : null}
        </div>
        <button type="button" className="photo-lightbox__close" onClick={onClose} autoFocus aria-label="Закрыть просмотр фотографий">
          <Icon name="close" /><span>Закрыть</span>
        </button>
      </div>
      <div className="photo-lightbox__stage" data-lightbox-bg="true" onPointerDown={onPointerDown} onPointerUp={onPointerUp} onPointerCancel={() => { dragRef.current = null; }}>
        <img className="photo-lightbox__img" src={photos[current]} alt={title ? `${title} — фото ${current + 1}` : `Фотография ${current + 1}`} draggable={false} />
        {total > 1 ? (
          <>
            <button type="button" className="photo-lightbox__nav photo-lightbox__nav--prev" aria-label="Предыдущая фотография" onClick={(e) => { e.stopPropagation(); go(current - 1); }}>
              <Icon name="arrow-left" />
            </button>
            <button type="button" className="photo-lightbox__nav photo-lightbox__nav--next" aria-label="Следующая фотография" onClick={(e) => { e.stopPropagation(); go(current + 1); }}>
              <Icon name="chevron" />
            </button>
          </>
        ) : null}
      </div>
      <div className="photo-lightbox__footer" data-lightbox-bg="true">
        {total > 1 ? (
          <div className="photo-lightbox__dots">
            {photos.map((src, i) => (
              <button key={`${src}-${i}`} type="button" className={`photo-lightbox__dot${i === current ? ' is-active' : ''}`} aria-label={`Показать фотографию ${i + 1}`} aria-current={i === current ? 'true' : undefined} onClick={() => go(i)} />
            ))}
          </div>
        ) : null}
      </div>
    </div>,
    kioskRoot
  );
}

function NewsDialogGallery({ photos, title, onOpenLightbox }) {
  const total = photos.length;
  const [index, setIndex] = useState(0);
  if (!total) return null;
  const current = wrapIndex(index, total);
  const openLightbox = () => onOpenLightbox({ photos, index: current, onIndexChange: setIndex, title });

  return (
    <div className="news-dialog-gallery">
      <div className="news-dialog-gallery__stage">
        <button type="button" className="news-dialog-gallery__open" onClick={openLightbox} aria-label="Открыть фотографию крупно">
          <img src={photos[current]} alt={title || ''} draggable={false} />
        </button>
        <div className="news-dialog-gallery__zoom">Нажмите, чтобы увеличить</div>
        {total > 1 ? (
          <>
            <button type="button" className="news-dialog-gallery__nav news-dialog-gallery__nav--prev" aria-label="Предыдущая фотография" onClick={() => setIndex(i => wrapIndex(i - 1, total))}>
              <Icon name="arrow-left" />
            </button>
            <button type="button" className="news-dialog-gallery__nav news-dialog-gallery__nav--next" aria-label="Следующая фотография" onClick={() => setIndex(i => wrapIndex(i + 1, total))}>
              <Icon name="chevron" />
            </button>
            <div className="news-dialog-gallery__count">{current + 1} / {total}</div>
          </>
        ) : null}
      </div>
      {total > 1 ? (
        <div className="news-dialog-gallery__thumbs">
          {photos.map((src, i) => (
            <button key={`${src}-${i}`} type="button" className={`news-dialog-gallery__thumb${i === current ? ' is-active' : ''}`} aria-label={`Показать фотографию ${i + 1}`} aria-current={i === current ? 'true' : undefined} onClick={() => setIndex(i)}>
              <img src={src} alt="" loading="lazy" draggable={false} />
            </button>
          ))}
        </div>
      ) : null}
    </div>
  );
}

function NewsCard({ item, onOpen, onOpenLightbox, paused }) {
  const photos = itemPhotos(item);
  const total = photos.length;
  const [index, setIndex] = useState(0);
  const current = wrapIndex(index, total);

  useEffect(() => {
    if (total < 2 || paused) return undefined;
    if (typeof window !== 'undefined' && window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return undefined;
    const timer = setTimeout(() => {
      setIndex(prev => wrapIndex(prev + 1, total));
    }, CARD_SLIDE_MS);
    return () => clearTimeout(timer);
  }, [current, total, paused]);

  return (
    <article className="news-card">
      <div className={`news-card__visual${total ? ' news-card__visual--photo' : ''}`}>
        {total ? (
          <>
            <button type="button" className="news-card__photo-open" onClick={() => onOpenLightbox({ photos, index: current, onIndexChange: setIndex, title: item.title })} aria-label={`Смотреть фотографии: ${item.title}`}>
              {photos.map((src, i) => (
                <img key={src} src={src} alt="" className={i === current ? 'is-active' : ''} loading="eager" draggable={false} />
              ))}
            </button>
            {total > 1 ? (
              <>
                <button type="button" className="news-card__arrow news-card__arrow--prev" aria-label="Предыдущая фотография" onClick={(e) => { e.stopPropagation(); setIndex(i => wrapIndex(i - 1, total)); }}>
                  <Icon name="arrow-left" />
                </button>
                <button type="button" className="news-card__arrow news-card__arrow--next" aria-label="Следующая фотография" onClick={(e) => { e.stopPropagation(); setIndex(i => wrapIndex(i + 1, total)); }}>
                  <Icon name="chevron" />
                </button>
                <div className="news-card__dots">
                  {photos.map((src, i) => (
                    <button key={`${src}-${i}`} type="button" className={`news-card__dot${i === current ? ' is-active' : ''}`} aria-label={`Фотография ${i + 1} из ${total}`} aria-current={i === current ? 'true' : undefined} onClick={(e) => { e.stopPropagation(); setIndex(i); }} />
                  ))}
                </div>
                <div className="news-card__count">{current + 1} / {total}</div>
              </>
            ) : null}
          </>
        ) : (
          <><Icon name={item.tag === 'Достижения' ? 'star' : 'news'} className="news-card__placeholder-icon" /><span>МЦК-КТИТС<br />{item.tag}</span></>
        )}
      </div>
      <div className="news-card__body">
        <div className="news-card__meta"><span className="news-card__tag">{item.tag}</span><time>{item.date}</time></div>
        <h3>{item.title}</h3>
        <p>{item.text}</p>
        <button className="news-card__open" onClick={() => onOpen(item.id)}>Читать подробнее <Icon name="chevron" /></button>
        <SourceLink item={item} />
      </div>
    </article>
  );
}

export function NewsScreen() {
  const data = useContext(DataContext);
  const { navigate } = useContext(UIContext);
  const params = useParams();
  const [category, setCategory] = useState('Все');
  const [lightbox, setLightbox] = useState(null);
  const categories = ['Все', ...new Set(data.NEWS.map(item => item.tag))];
  const items = data.NEWS.filter(item => category === 'Все' || item.tag === category);
  const activeId = params.id ? Number(params.id) : null;
  const active = data.NEWS.find(item => item.id === activeId) || null;
  const activePhotos = itemPhotos(active);
  const close = () => navigate('/news');
  const openLightbox = useCallback(config => setLightbox(config), []);
  const closeLightbox = useCallback(() => setLightbox(null), []);

  useEffect(() => {
    if (!active || lightbox) return undefined;
    const onKey = (event) => {
      if (event.key === 'Escape') close();
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [active, lightbox, navigate]);

  return (
    <section className="screen screen--page screen--news" aria-labelledby="newsTitle">
      <PageHeading title="Новости" sub="Публикации с официального сайта МЦК-КТИТС" />
      <div className="chips" aria-label="Фильтр новостей">
        {categories.map(cat => (
          <button
            key={cat}
            className={`chip${cat === category ? ' is-on' : ''}`}
            aria-pressed={cat === category}
            onClick={() => setCategory(cat)}
          >{cat}</button>
        ))}
      </div>
      {items.length ? (
        <div className="news-grid">
          {items.map(item => <NewsCard key={item.id} item={item} onOpen={(id) => navigate(`/news/${id}`)} onOpenLightbox={openLightbox} paused={Boolean(active) || Boolean(lightbox)} />)}
        </div>
      ) : (
        <div className="empty-state"><h3>Новостей в этой категории нет</h3><p>Выберите другую категорию или загляните позже.</p></div>
      )}
      {active && (
        <PostDialog metaTag={active.tag} metaTime={active.date} title={active.title} onClose={close}>
          <NewsDialogGallery photos={activePhotos} title={active.title} onOpenLightbox={openLightbox} />
          <p className="dialog-text">{active.text}</p>
          {active.details ? <p className="dialog-text">{active.details}</p> : null}
          <SourceDetails item={active} />
        </PostDialog>
      )}
      {lightbox && (
        <PhotoLightbox
          photos={lightbox.photos}
          initialIndex={lightbox.index}
          onIndexChange={lightbox.onIndexChange}
          onClose={closeLightbox}
          title={lightbox.title}
        />
      )}
    </section>
  );
}

function EventCard({ event, onOpen }) {
  return (
    <article className="event-card">
      <svg className="event-date event-date--svg" viewBox="0 0 112 116" role="img" aria-label={`${event.d} ${event.m}`}>
        <rect x="18" y="12" width="76" height="68" rx="10" fill="var(--color-surface)" stroke="var(--color-accent)" strokeWidth="3" />
        <path d="M18 22a10 10 0 0 1 10-10h56a10 10 0 0 1 10 10v10H18Z" fill="var(--color-accent)" />
        <path d="M38 4v12M74 4v12" stroke="var(--color-accent)" strokeWidth="5" strokeLinecap="round" />
        <text x="56" y="66" textAnchor="middle" fontSize="34" fontWeight="800" fill="var(--color-text)">{event.d}</text>
        <text x="56" y="102" textAnchor="middle" fontSize="19" fontWeight="700" fill="var(--color-text-soft)">{event.m}</text>
      </svg>
      <div>
        <h3>{event.title}</h3>
        {(event.place || event.time) ? (
          <div className="event-card__details">
            {event.place ? <span><Icon name="pin" />{event.place}</span> : null}
            {event.time ? <span><Icon name="clock" />{event.time}</span> : null}
          </div>
        ) : null}
      </div>
      <div className="event-card__actions">
        <SourceLink item={event} />
        <button className="btn btn--ghost" onClick={() => onOpen(event.id)}>Подробнее</button>
      </div>
    </article>
  );
}

export function EventsScreen() {
  const data = useContext(DataContext);
  const { navigate, toast } = useContext(UIContext);
  const params = useParams();
  const [view, setView] = useState('upcoming');
  const upcoming = data.EVENTS || [];
  const archive = data.EVENTS_ARCHIVE || [];
  const items = view === 'archive' ? archive : upcoming;
  const activeId = params.id ? Number(params.id) : null;
  const active = upcoming.find(event => event.id === activeId) || archive.find(event => event.id === activeId) || null;
  const close = () => navigate('/events');
  const showOnMap = (event) => {
    const room = event.room_key;
    if (!room || !(window.KioskMap && window.KioskMap.findRoom(room))) {
      toast('Место проведения пока не отмечено на карте');
      return;
    }
    window.__kioskPendingRoom = room;
    close();
    navigate('/map');
  };
  return (
    <section className="screen screen--page screen--events" aria-labelledby="eventsTitle">
      <PageHeading title="Афиша событий" sub="Официальные анонсы, даты и места проведения" />
      <div className="chips" aria-label="Период афиши">
        <button className={`chip${view === 'upcoming' ? ' is-on' : ''}`} aria-pressed={view === 'upcoming'} onClick={() => setView('upcoming')}>Предстоящие</button>
        <button className={`chip${view === 'archive' ? ' is-on' : ''}`} aria-pressed={view === 'archive'} onClick={() => setView('archive')}>Архив</button>
      </div>
      {items.length ? (
        <div className="events-list">
          {items.map((event, index) => (
            <EventCard key={event.id !== undefined ? event.id : index} event={event} onOpen={(id) => navigate(`/events/${id}`)} />
          ))}
        </div>
      ) : (
        <div className="events-empty">
          <Icon name="calendar" className="events-empty__icon" />
          <h3>{view === 'archive' ? 'Архив мероприятий пока пуст' : 'Будущих мероприятий пока нет'}</h3>
          <p>{view === 'archive' ? 'Прошедшие и отменённые мероприятия появятся здесь.' : 'Новые анонсы с датой проведения появятся здесь после следующего обновления данных администратором.'}</p>
        </div>
      )}
      {active && (
        <PostDialog metaTag={eventDateRange(active)} metaTime={active.time} title={active.title} onClose={close}>
          {active.description ? <p className="dialog-text">{active.description}</p> : null}
          <div className="event-dialog__details">
            {active.place ? <p><strong>Место:</strong> {active.place}</p> : null}
            {active.cost ? <p><strong>Стоимость:</strong> {active.cost}</p> : null}
            {active.participation ? <p><strong>Участие:</strong> {active.participation}</p> : null}
            {active.event_status ? <p><strong>Статус:</strong> {EVENT_STATUS_LABELS[active.event_status] || active.event_status}</p> : null}
          </div>
          <SourceDetails item={active} />
          <button className="btn btn--primary" onClick={() => showOnMap(active)}>Показать место на карте</button>
        </PostDialog>
      )}
    </section>
  );
}
