export function schoolDay(now, calendar = {}) {
  const local = new Date(now.getTime() - now.getTimezoneOffset() * 60000);
  const date = local.toISOString().slice(0, 10);
  const exception = calendar.exceptions?.[date];
  const holiday = calendar.vacations?.find(period => period.from <= date && date <= period.to);
  const weekday = exception?.weekday ?? now.getDay();
  if (exception?.closed || (!exception && holiday) || !weekday) {
    return { day: -1, label: exception?.label || holiday?.label || 'Выходной' };
  }
  return { day: weekday - 1, label: exception?.label || '' };
}

export function bellState(now, data, calendar) {
  const { day, label } = schoolDay(now, calendar);
  if (day < 0) return { day, title: label };
  const bells = day === 5 ? data.BELLS_SAT : data.BELLS_WEEK;
  const seconds = now.getHours()*3600 + now.getMinutes()*60 + now.getSeconds();
  function at(time) {
    const [hour, minute] = time.split(':').map(Number);
    return hour*3600 + minute*60;
  }
  for (const bell of bells) {
    if (seconds >= at(bell.end)) continue;
    const active = seconds >= at(bell.start);
    const remaining = at(active ? bell.end : bell.start) - seconds;
    return { day, pair: bell.n, title: active ? bell.n + ' пара' : 'До начала ' + bell.n + '-й пары',
      remaining, active, interval: bell.start + '–' + bell.end };
  }
  return { day, title: 'Занятия окончены' };
}
