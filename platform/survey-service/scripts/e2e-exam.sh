cat > /tmp/jdy2-e2e-exam.mjs <<'EOF'
const B = 'http://127.0.0.1:5174';
const j = async (method, url, body, token) => {
  const h = { Accept: 'application/json' };
  if (body) h['Content-Type'] = 'application/json';
  if (token) h.Authorization = `Bearer ${token}`;
  const r = await fetch(B + url, { method, headers: h, body: body ? JSON.stringify(body) : undefined });
  const t = await r.text();
  let d; try { d = JSON.parse(t); } catch { d = t; }
  return { status: r.status, data: d && typeof d === 'object' && 'data' in d ? d.data : d, raw: d };
};
const ok = (c, m) => console.log((c ? 'PASS ' : 'FAIL ') + m);

const login = await j('POST', '/api/v1/auth/login', { username: '13900001111', password: 'demo123456', company_id: 2, client: 'pc' });
const token = login.data?.token;
ok(!!token, 'login');

const tpls = await j('GET', '/api/v1/survey/templates', null, token);
const safety = tpls.data.find((t) => t.name.includes('安全培训考试'));
const made = await j('POST', `/api/v1/survey/templates/${safety.id}/use`, { title: 'E2E 安全培训考试' }, token);
const sv = made.data;
ok(sv?.schema?.exam?.enabled === true, `survey created id=${sv?.id}`);
await j('PUT', `/api/v1/survey/surveys/${sv.id}`, { settings: { limit_per: 'none' } }, token);
console.log('questions:', sv.schema.questions.map((q) => `${q.type}${q.required ? '*' : ''}`).join(', '));
const pub = await j('POST', `/api/v1/survey/surveys/${sv.id}/publish`, {}, token);
ok(pub.status === 200, 'publish');
const code = pub.data.code;

const authed = sv.settings.access === 'login';
const base = authed ? `/api/v1/survey/fill/${code}` : `/api/v1/survey-public/${code}`;

const right = {};
for (const q of sv.schema.questions) {
  const a = q.exam?.answer;
  if (a === null || a === undefined) continue;
  if (q.type === 'text') right[q.id] = a[0];
  else if (q.type === 'blank') right[q.id] = Object.fromEntries(Object.entries(a).map(([k, v]) => [k, v[0]]));
  else right[q.id] = a;
}
for (const q of sv.schema.questions) {
  if (q.id in right || !q.required) continue;
  if (q.options?.length) right[q.id] = q.type === 'checkbox' ? [q.options[0].id] : q.options[0].id;
  else if (q.type === 'text' || q.type === 'textarea') right[q.id] = 'test';
  else if (q.type === 'contact') right[q.id] = Object.fromEntries((q.props.fields || []).map((f) => [f, f === 'phone' ? '13800000000' : f === 'email' ? 'a@b.cn' : 'test']));
}
const sub = async (answers, dev, extra = {}) =>
  j('POST', `${base}/responses`, { answers, others: {}, duration_sec: 30, started_at: null, device_id: dev, ...extra }, authed ? token : null);

const r1 = await sub(right, 'e2e-a');
if (r1.status !== 201) console.log('r1 errors', JSON.stringify(r1.raw));
console.log('r1', r1.status, JSON.stringify(r1.data?.exam && { score: r1.data.exam.score, total: r1.data.exam.total, passed: r1.data.exam.passed, counts: r1.data.exam.counts }));
ok(r1.status === 201 && r1.data.exam?.score === r1.data.exam?.total && r1.data.exam.passed, 'all right -> full score & passed');

const wrong = { ...right };
for (const q of sv.schema.questions) {
  if (!q.exam?.answer) continue;
  if (['radio', 'select', 'judge'].includes(q.type)) wrong[q.id] = q.options.find((o) => o.id !== q.exam.answer).id;
  if (q.type === 'checkbox') wrong[q.id] = [q.exam.answer[0]];
  if (q.type === 'blank') wrong[q.id] = Object.fromEntries(Object.keys(q.exam.answer).map((k, i) => [k, i === 0 ? q.exam.answer[k][0] : 'x']));
}
const r2 = await sub(wrong, 'e2e-b');
console.log('r2', r2.status, r2.data.exam?.score, '/', r2.data.exam?.total, 'passed', r2.data.exam?.passed, 'counts', JSON.stringify(r2.data.exam?.counts));
ok(r2.status === 201 && r2.data.exam.score < r2.data.exam.total, 'wrong answers lose points (checkbox subset / blank partial)');
for (const x of r2.data.exam?.items ?? []) console.log(`  #${x.number} ${x.status} ${x.score}/${x.max} your=${x.your} correct=${x.correct}`);

const firstQ = sv.schema.questions.find((q) => q.exam?.answer);
const r3 = await sub({ [firstQ.id]: right[firstQ.id] }, 'e2e-c', { timeout: true });
ok(r3.status === 201 && r3.data.timed_out === true, `timeout submit accepted, score=${r3.data?.exam?.score}`);
const r4 = await sub({ [firstQ.id]: right[firstQ.id] }, 'e2e-d');
ok(r4.status === 422, `non-timeout partial submit rejected (${r4.status})`);

const st = await j('GET', `/api/v1/survey/surveys/${sv.id}/stats?fresh=1`, null, token);
console.log('stats.exam', JSON.stringify(st.data.exam));
ok(st.data.exam?.graded >= 3, 'stats exam graded>=3');
console.log('per-question:', st.data.questions.filter((q) => q.exam).map((q) => `${q.type}:${q.exam.correct_rate}%`).join(', '));
console.log('SURVEY_ID', sv.id, 'CODE', code, 'ACCESS', sv.settings.access);
EOF
node /tmp/jdy2-e2e-exam.mjs
