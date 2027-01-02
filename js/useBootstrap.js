import { geometry } from './geometry.mjs';
import { useState, useEffect, useCallback, useRef, fetchBootstrap } from './core.jsx';

const key = 'ktits:public:v1:' + location.pathname;

function cached() {
  try {
    const saved = JSON.parse(localStorage.getItem(key));
    if (saved?.data?.ok && Date.now() - saved.time < 86400000) return saved;
  } catch { /* Storage can be disabled on managed terminals. */ }
  return null;
}

export function useBootstrap() {
  const [snapshot, save] = useState(cached);
  const [error, fail] = useState(null);
  const [attempt, retry] = useState(0);
  const load = useCallback(() => retry(n => n + 1), []);
  const previous = useRef('');
  useEffect(() => {
    let timer, controller, stopped = false;
    let delay = 5000;
    async function refresh() {
      controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 12000);
      try {
        const data = await fetchBootstrap(controller.signal);
        if (stopped) return;
        const json = JSON.stringify(data);
        const time = Date.now();
        const changed = previous.current !== json;
        previous.current = json;
        save(old => {
          if (!changed && old) return { ...old, time };
          if (old && JSON.stringify(old.data.FLOOR_PLANS) === JSON.stringify(data.FLOOR_PLANS)) {
            return { data: { ...data, FLOOR_PLANS: old.data.FLOOR_PLANS }, time };
          }
          return { data, time };
        });
        try { localStorage.setItem(key, JSON.stringify({ data, time })); } catch {}
        window.dispatchEvent(new CustomEvent('ktits:health', { detail: { ok: true, time } }));
        fail(null);
        delay = 5000;
        timer = setTimeout(refresh, 120000);
      } catch {
        if (stopped) return;
        window.dispatchEvent(new CustomEvent('ktits:health', { detail: { ok: false, time: Date.now() } }));
        fail('Нет связи с сервером');
        timer = setTimeout(refresh, delay);
        delay = Math.min(delay * 2, 60000);
      } finally {
        clearTimeout(timeout);
      }
    }
    refresh();
    window.addEventListener('online', load);
    return () => {
      stopped = true;
      clearTimeout(timer);
      controller.abort();
      window.removeEventListener('online', load);
    };
  }, [attempt, load]);
  return { data: snapshot?.data && { ...snapshot.data, FLOOR_PLANS: geometry(snapshot.data.FLOOR_PLANS) }, time: snapshot?.time, error, load };
}
