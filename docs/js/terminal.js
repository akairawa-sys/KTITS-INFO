const params = new URLSearchParams(location.search);
const id = params.get('terminal') || params.get('screen');
const profiles = window.KTITS_TERMINALS || {};
const configured = id && Object.hasOwn(profiles, id) ? profiles[id] : null;
export const terminal = configured
  ? { ...configured, id }
  : { id: null, idleSeconds: 90, seasonal: true, quality: 'auto' };
const constrained = navigator.connection?.saveData || navigator.deviceMemory <= 2
  || navigator.hardwareConcurrency < 6 || matchMedia('(prefers-reduced-motion: reduce)').matches;
export const quality = terminal.quality === 'auto' ? (constrained ? 'low' : 'high') : terminal.quality;
