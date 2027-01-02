// Public configuration. Set reverse only after checking the direction on site.
window.KTITS_TERMINALS = {
  '1': {
    origin: { plan: 'uk1', kind: 'entrance', key: 'entrance', label: 'Главный вход' },
    quality: 'low', reverse: false, idleSeconds: 90, seasonal: true
  },
  '2': {
    origin: { plan: 'lk1', kind: 'passage', key: 'pass-uk', label: 'Переход · Лабораторный корпус' },
    quality: 'auto', reverse: false, idleSeconds: 90, seasonal: true
  }
};
