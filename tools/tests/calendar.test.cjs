const test = require('node:test');
const assert = require('node:assert/strict');

test('Vacation, teaching Saturday override and bell boundaries', async () => {
  const { bellState } = await import('../../js/calendar.mjs');
  const calendar = { vacations: [{from:'2026-01-01', to:'2026-01-03', label:'Каникулы'}],
    exceptions: {'2026-01-02': {weekday:6}, '2026-01-05': {closed:true}} };
  const data = { BELLS_SAT: [{n:1, start:'08:00', end:'09:30'}], BELLS_WEEK: [] };
  const state = date => bellState(new Date(date), data, calendar);
  assert.equal(state('2026-01-03T08:00').title, 'Каникулы');
  assert.equal(state('2026-01-02T07:59:59').remaining, 1);
  assert.equal(state('2026-01-02T08:00').active, true);
  assert.equal(state('2026-01-02T09:30').pair, undefined);
  assert.equal(state('2026-01-05T08:00').day, -1);
});
