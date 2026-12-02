<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>لوحة المسؤول اللحظية — الطلبات</title>
<style>
  :root { --bg:#0f172a; --card:#1e293b; --border:#334155; --text:#f1f5f9; --muted:#94a3b8; --blue:#38bdf8; --green:#22c55e; --red:#ef4444; --amber:#f59e0b; }
  * { box-sizing:border-box; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; }
  body { margin:0; background:var(--bg); color:var(--text); padding:20px; }
  .wrap { max-width:1100px; margin:0 auto; display:grid; gap:16px; }
  .nav { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
  .nav a { color:var(--blue); text-decoration:none; margin-inline-start:14px; font-size:14px; }
  .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:16px; }
  h1 { margin:0; font-size:22px; }
  h2 { margin:0 0 12px; font-size:16px; color:var(--blue); }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
  input, button { padding:9px 12px; border-radius:8px; border:1px solid var(--border); background:#0f172a; color:var(--text); font-size:14px; }
  button { cursor:pointer; background:#2563eb; border-color:#2563eb; font-weight:600; }
  button:hover { background:#1d4ed8; }
  button.sec { background:#334155; border-color:#475569; }
  button.ok { background:#16a34a; border-color:#16a34a; padding:5px 9px; font-size:12px; }
  button.ship { background:#7c3aed; border-color:#7c3aed; padding:5px 9px; font-size:12px; }
  button.deliv { background:#0284c7; border-color:#0284c7; padding:5px 9px; font-size:12px; }
  button.cancel { background:#dc2626; border-color:#dc2626; padding:5px 9px; font-size:12px; }
  table { width:100%; border-collapse:collapse; margin-top:10px; font-size:14px; }
  th, td { text-align:right; padding:10px 8px; border-bottom:1px solid var(--border); }
  th { color:var(--muted); font-weight:600; }
  .badge { display:inline-block; padding:3px 9px; border-radius:999px; font-size:12px; font-weight:700; }
  .b-pending { background:#f59e0b33; color:#fbbf24; border:1px solid #f59e0b66; }
  .b-confirmed { background:#38bdf833; color:#38bdf8; border:1px solid #38bdf866; }
  .b-shipped { background:#a855f733; color:#c084fc; border:1px solid #a855f766; }
  .b-delivered { background:#22c55e33; color:#4ade80; border:1px solid #22c55e66; }
  .b-cancelled { background:#ef444433; color:#f87171; border:1px solid #ef444466; }
  .new-row { animation: newRowFlash 2.2s ease; }
  @keyframes newRowFlash { 0% { background:#14532d99; } 100% { background:transparent; } }
  .alert { padding:10px 12px; border-radius:8px; font-size:14px; margin-top:10px; }
  .alert-err { background:#7f1d1d66; border:1px solid var(--red); color:#fecaca; }
  .alert-ok { background:#14532d66; border:1px solid var(--green); color:#bbf7d0; }
  .log { background:#020617; border:1px solid var(--border); border-radius:8px; padding:10px; max-height:200px; overflow:auto; font-family:monospace; font-size:13px; direction:ltr; text-align:left; }
  .log div { padding:3px 0; border-bottom:1px solid #1e293b; }
  .muted { color:var(--muted); font-size:13px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="nav">
    <h1>لوحة المسؤول اللحظية (Admin Dashboard)</h1>
    <div>
      <a href="/track">صفحة متابعة الطلب (الزبون)</a>
      <a href="/docs">توثيق API</a>
    </div>
  </div>

  <div class="card">
    <h2>1) تسجيل دخول المسؤول (JWT)</h2>
    <div class="row">
      <input id="email" type="email" value="admin@example.com" placeholder="البريد الإلكتروني" style="min-width:220px">
      <input id="password" type="password" value="Admin@12345" placeholder="كلمة المرور">
      <button onclick="login()">دخول واشتراك فوري</button>
      <button class="sec" onclick="fillAndLogin('admin@example.com','Admin@12345')">حساب المسؤول</button>
      <button class="sec" onclick="fillAndLogin('customer1@example.com','Customer@123')">تجربة دخول زبون (إثبات 403)</button>
    </div>
    <div id="authMsg" class="muted" style="margin-top:8px">لم يتم تسجيل الدخول بعد.</div>
    <div id="wsStatus" class="muted" style="margin-top:6px">قناة WebSocket (<code>private-admin.orders</code>): غير متصل</div>
    <div id="permAlert"></div>
  </div>

  <div class="card">
    <div class="row" style="justify-content:space-between">
      <h2 style="margin:0">2) الطلبات الواردة (تظهر فوراً دون تحديث الصفحة)</h2>
      <button class="sec" onclick="loadOrders()">تحديث يدوي</button>
    </div>
    <table>
      <thead>
        <tr>
          <th>رقم الطلب</th>
          <th>الزبون</th>
          <th>الإجمالي</th>
          <th>الحالة</th>
          <th>الوقت</th>
          <th>تغيير الحالة (يبث فوراً للزبون)</th>
        </tr>
      </thead>
      <tbody id="ordersBody">
        <tr><td colspan="6" class="muted">سجّل دخول المسؤول لعرض الطلبات واستقبال الطلبات الجديدة لحظياً.</td></tr>
      </tbody>
    </table>
  </div>

  <div class="card">
    <h2>سجل الأحداث اللحظية (Live Event Log)</h2>
    <div id="eventLog" class="log"></div>
  </div>
</div>

<script>
const REVERB_KEY = @json($reverbKey);
const REVERB_PORT = @json($reverbPort);
const REVERB_PUBLIC_URL = @json($reverbPublicUrl);
const CHANNEL = 'private-admin.orders';

let token = null;
let currentUser = null;
let ws = null;
const ordersMap = new Map();

function wsBaseUrl() {
  if (REVERB_PUBLIC_URL) return REVERB_PUBLIC_URL.replace(/\/$/, '');
  const proto = location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${proto}//${location.hostname}:${REVERB_PORT}`;
}

function escapeHtml(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function logEvent(msg) {
  const el = document.getElementById('eventLog');
  const div = document.createElement('div');
  div.textContent = `[${new Date().toLocaleTimeString()}] ${msg}`;
  el.prepend(div);
}

function showAlert(text, ok = false) {
  const el = document.getElementById('permAlert');
  el.innerHTML = text ? `<div class="alert ${ok ? 'alert-ok' : 'alert-err'}">${escapeHtml(text)}</div>` : '';
}

async function api(path, opts = {}) {
  const headers = { 'Accept': 'application/json', ...(opts.headers || {}) };
  if (opts.body && !headers['Content-Type']) headers['Content-Type'] = 'application/json';
  if (token) headers['Authorization'] = `Bearer ${token}`;
  const res = await fetch(`/api/v1${path}`, { ...opts, headers });
  const text = await res.text();
  let json = null;
  try { json = text ? JSON.parse(text) : null; } catch {}
  return { ok: res.ok, status: res.status, json };
}

async function fillAndLogin(email, password) {
  document.getElementById('email').value = email;
  document.getElementById('password').value = password;
  await login();
}

async function login() {
  showAlert('');
  ordersMap.clear();
  renderOrders();
  const email = document.getElementById('email').value.trim();
  const password = document.getElementById('password').value;
  const res = await api('/auth/login', { method: 'POST', body: JSON.stringify({ email, password }) });
  if (!res.ok) {
    document.getElementById('authMsg').innerHTML = `<span style="color:var(--red)">فشل الدخول (${res.status}): ${escapeHtml(res.json?.error?.message || '')}</span>`;
    return;
  }
  token = res.json.data.access_token;
  currentUser = res.json.data.user;
  document.getElementById('authMsg').innerHTML =
    `<span style="color:var(--green)">تم الدخول: ${escapeHtml(currentUser.name)} — الدور: <strong>${escapeHtml(currentUser.role)}</strong></span>`;
  logEvent(`Authenticated as ${currentUser.email} (role=${currentUser.role})`);

  connectAdminChannel();
  if (currentUser.role === 'admin') {
    await loadOrders();
  }
}

async function loadOrders() {
  if (!token || currentUser?.role !== 'admin') return;
  const res = await api('/orders?per_page=20');
  if (!res.ok) return;
  for (const o of (res.json?.data || [])) {
    ordersMap.set(o.id, {
      id: o.id,
      customer: `User #${o.user_id}`,
      total: o.total,
      status: o.status,
      created_at: o.created_at,
      isNew: false,
    });
  }
  renderOrders();
}

function actionButtons(o) {
  const btns = [];
  if (o.status === 'pending') {
    btns.push(`<button class="ok" onclick="changeStatus(${o.id},'confirmed')">موافقة (confirm)</button>`);
    btns.push(`<button class="cancel" onclick="changeStatus(${o.id},'cancelled')">إلغاء</button>`);
  } else if (o.status === 'confirmed') {
    btns.push(`<button class="ship" onclick="changeStatus(${o.id},'shipped')">شحن (ship)</button>`);
    btns.push(`<button class="cancel" onclick="changeStatus(${o.id},'cancelled')">إلغاء</button>`);
  } else if (o.status === 'shipped') {
    btns.push(`<button class="deliv" onclick="changeStatus(${o.id},'delivered')">تسليم (deliver)</button>`);
  } else {
    btns.push('<span class="muted">حالة نهائية</span>');
  }
  return btns.join(' ');
}

function renderOrders(highlightId = null) {
  const tbody = document.getElementById('ordersBody');
  const rows = Array.from(ordersMap.values()).sort((a, b) => b.id - a.id);
  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="6" class="muted">لا توجد طلبات معروضة حالياً.</td></tr>';
    return;
  }
  tbody.innerHTML = rows.map(o => `
    <tr class="${o.id === highlightId ? 'new-row' : ''}">
      <td><strong>#${o.id}</strong> ${o.isNew ? '<span class="badge b-delivered">جديد</span>' : ''}</td>
      <td>${escapeHtml(o.customer)}</td>
      <td>$${escapeHtml(o.total)}</td>
      <td><span class="badge b-${escapeHtml(o.status)}">${escapeHtml(o.status)}</span></td>
      <td class="muted">${escapeHtml(o.created_at || '')}</td>
      <td>${actionButtons(o)}</td>
    </tr>
  `).join('');
}

async function changeStatus(orderId, status) {
  const res = await api(`/orders/${orderId}/status`, {
    method: 'PATCH',
    body: JSON.stringify({ status }),
  });
  if (!res.ok) {
    showAlert(`فشل تغيير حالة الطلب #${orderId} (${res.status}): ${res.json?.error?.message || ''}`);
    return;
  }
  const existing = ordersMap.get(orderId);
  if (existing) {
    existing.status = res.json.data.status;
    existing.isNew = false;
  }
  renderOrders(orderId);
  showAlert(`تم تحديث الطلب #${orderId} إلى ${status} — وبُث التحديث فوراً للزبون.`, true);
  logEvent(`PATCH /orders/${orderId}/status => ${status}`);
}

function connectAdminChannel() {
  if (ws) { try { ws.close(); } catch {} ws = null; }
  const url = `${wsBaseUrl()}/app/${encodeURIComponent(REVERB_KEY)}?protocol=7&client=js&version=8.4.0&flash=false`;
  document.getElementById('wsStatus').textContent = `قناة WebSocket (${CHANNEL}): جاري الاتصال...`;
  logEvent(`Connecting WS ${url}`);

  ws = new WebSocket(url);
  ws.onmessage = async (ev) => {
    const msg = JSON.parse(ev.data);
    if (msg.event === 'pusher:ping') {
      ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
      return;
    }
    if (msg.event === 'pusher:connection_established') {
      const payload = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
      const socketId = payload.socket_id;
      logEvent(`WS connected (socket_id=${socketId}), authorizing ${CHANNEL}`);

      const authRes = await api('/broadcasting/auth', {
        method: 'POST',
        body: JSON.stringify({ socket_id: socketId, channel_name: CHANNEL }),
      });

      if (!authRes.ok) {
        const code = authRes.json?.error?.code || authRes.status;
        const message = authRes.json?.error?.message || 'غير مصرح';
        document.getElementById('wsStatus').innerHTML = `<span style="color:var(--red)">مرفوض (${authRes.status} ${escapeHtml(code)})</span>`;
        showAlert(`تم رفض دخول لوحة المسؤول (${CHANNEL}) — (${authRes.status} ${code}): ${message}`);
        logEvent(`AUTH REJECTED (${authRes.status} ${code}) for ${CHANNEL}`);
        ws.close();
        return;
      }

      ws.send(JSON.stringify({
        event: 'pusher:subscribe',
        data: { channel: CHANNEL, auth: authRes.json.auth },
      }));
      return;
    }
    if (msg.event === 'pusher_internal:subscription_succeeded') {
      document.getElementById('wsStatus').innerHTML = `<span style="color:var(--green)">متصل ومشترك لحظياً في ${CHANNEL} ✅</span>`;
      showAlert('لوحة المسؤول متصلة لحظياً! أي طلب جديد سيظهر هنا فوراً دون تحديث الصفحة.', true);
      logEvent(`SUBSCRIBED to ${CHANNEL}`);
      return;
    }
    if (msg.event === 'order.created') {
      const d = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
      logEvent(`EVENT order.created: Order #${d.order_id} by ${d.customer_name} ($${d.total})`);
      ordersMap.set(d.order_id, {
        id: d.order_id,
        customer: `${d.customer_name} (${d.customer_email})`,
        total: d.total,
        status: d.status,
        created_at: d.created_at,
        isNew: true,
      });
      renderOrders(d.order_id);
      showAlert(`وصل طلب جديد لحظياً! طلب رقم #${d.order_id} من ${d.customer_name} بقيمة $${d.total}`, true);
      return;
    }
    if (msg.event === 'order.status_changed') {
      const d = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
      logEvent(`EVENT order.status_changed: #${d.order_id} ${d.from} -> ${d.to}`);
      const existing = ordersMap.get(d.order_id);
      if (existing) {
        existing.status = d.to;
        existing.isNew = false;
        renderOrders(d.order_id);
      }
    }
  };
  ws.onerror = () => {
    document.getElementById('wsStatus').innerHTML = '<span style="color:var(--red)">تعذر الاتصال بخادم WebSocket (تحقق من reverb على المنفذ ' + REVERB_PORT + ')</span>';
  };
}
</script>
</body>
</html>
