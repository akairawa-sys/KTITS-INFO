// Read-only external check for an HTTP agent or an orchestration job.
const base = process.argv[2];
if (!base) throw new Error('Provide the public kiosk base URL with a trailing slash');
const start = performance.now();
try {
  const url = new URL('api/index.php?action=bootstrap', base);
  const response = await fetch(url, { signal: AbortSignal.timeout(12000), redirect: 'error' });
  if (!response.ok) throw new Error('HTTP ' + response.status);
  const data = await response.json();
  const floors = data.FLOOR_PLANS?.length;
  const groups = data.SCHEDULE_FULL?.groups?.length;
  if (!data.ok || !floors || !groups) throw new Error('Incomplete bootstrap');
  console.log(JSON.stringify({ ok: 1, floors, groups, ms: Math.round(performance.now()-start) }));
} catch (error) {
  console.log(JSON.stringify({ ok: 0, error: error.message }));
  process.exitCode = 1;
}
