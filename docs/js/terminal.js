const params = new URLSearchParams(location.search);
const id = params.get('terminal') || params.get('screen');
const profiles = window.KTITS_TERMINALS || {};
const configured = id && Object.hasOwn(profiles, id) ? profiles[id] : null;
export const terminal = configured
  ? { ...configured, id }
  : { id: null, idleSeconds: 90, seasonal: true, quality: 'auto' };
export const quality = terminal.quality === 'auto'
  ? (navigator.hardwareConcurrency >= 6 ? 'high' : 'low')
  : terminal.quality;
