<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>متابعة الطلب لحظياً — الزبون</title>
<style>
  :root { --bg:#0f172a; --card:#1e293b; --border:#334155; --text:#f1f5f9; --muted:#94a3b8; --blue:#38bdf8; --green:#22c55e; --red:#ef4444; --amber:#f59e0b; }
  * { box-sizing:border-box; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; }
  body { margin:0; background:var(--bg); color:var(--text); padding:20px; }
  .wrap { max-width:960px; margin:0 auto; display:grid; gap:16px; }
  .nav { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
  .nav a { color:var(--blue); text-decoration:none; margin-inline-start:14px; font-size:14px; }
  .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:16px; }
  h1 { margin:0; font-size:22px; }
  h2 { margin:0 0 12px; font-size:16px; color:var(--blue); }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
  input, select, button { padding:9px 12px; border-radius:8px; border:1px solid var(--border); background:#0f172a; color:var(--text); font-size:14px; }
  button { cursor:pointer; background:#2563eb; border-color:#2563eb; font-weight:600; }
  button:hover { background:#1d4ed8; }
  button.sec { background:#334155; border-color:#475569; }
  button.sec:hover { background:#475569; }
  button.green { background:#16a34a; border-color:#16a34a; }
  .badge { display:inline-block; padding:4px 10px; border-radius:999px; font-size:13px; font-weight:700; }
  .b-pending { background:#f59e0b33; color:#fbbf24; border:1px solid #f59e0b66; }
  .b-confirmed { background:#38bdf833; color:#38bdf8; border:1px solid #38bdf866; }
  .b-shipped { background:#a855f733; color:#c084fc; border:1px solid #a855f766; }
  .b-delivered { background:#22c55e33; color:#4ade80; border:1px solid #22c55e66; }
  .b-cancelled { background:#ef444433; color:#f87171; border:1px solid #ef444466; }
  .status-box { padding:14px; border-radius:10px; background:#0f172a; border:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
  .flash { animation: flashAnim 1.4s ease; }
  @keyframes flashAnim { 0% { box-shadow:0 0 0 3px var(--green); background:#14532d55; } 100% { box-shadow:none; background:#0f172a; } }
  .alert { padding:10px 12px; border-radius:8px; font-size:14px; margin-top:10px; }
  .alert-err { background:#7f1d1d66; border:1px solid var(--red); color:#fecaca; }
  .alert-ok { background:#14532d66; border:1px solid var(--green); color:#bbf7d0; }
  .log { background:#020617; border:1px solid var(--border); border-radius:8px; padding:10px; max-height:220px; overflow:auto; font-family:monospace; font-size:13px; direction:ltr; text-align:left; }
  .log div { padding:3px 0; border-bottom:1px solid #1e293b; }
  .orders-list { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
  .order-pill { padding:6px 10px; border-radius:8px; background:#0f172a; border:1px solid var(--border); cursor:pointer; font-size:13px; }
  .order-pill:hover { border-color:var(--blue); }
  .muted { color:var(--muted); font-size:13px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="nav">
    <h1>صفحة متابعة الطلب لحظياً (الزبون)</h1>
    <div>
      <a href="/admin">لوحة المسؤول</a>
      <a href="/docs">توثيق API</a>
    </div>
  </div>

  <div class="card">
    <h2>1) تسجيل الدخول (JWT)</h2>
    <div class="row">
      <input id="email" type="email" value="customer1@example.com" placeholder="البريد الإلكتروني" style="min-width:220px">
      <input id="password" type="password" value="Customer@123" placeholder="كلمة المرور">
      <button onclick="login()">تسجيل الدخول</button>
      <button class="sec" onclick="fillAndLogin('customer1@example.com','Customer@123')">customer1</button>
      <button class="sec" onclick="fillAndLogin('customer2@example.com','Customer@123')">customer2</button>
    </div>
    <div id="authMsg" class="muted" style="margin-top:8px">لم يتم تسجيل الدخول بعد.</div>
  </div>

  <div class="card">
    <h2>2) إنشاء طلب جديد أو اختيار طلب للمتابعة</h2>
    <div class="row">
      <select id="productSelect" style="min-width:220px"><option value="1">منتج #1</option></select>
      <input id="qty" type="number" min="1" value="1" style="width:80px">
      <button class="green" onclick="createOrder()">إنشاء طلب جديد + متابعته فوراً</button>
      <button class="sec" onclick="loadMyOrders()">تحديث قائمة طلباتي</button>
    </div>
    <div class="row" style="margin-top:12px">
      <input id="orderIdInput" type="number" min="1" value="{{ $initialOrderId ?? '' }}" placeholder="رقم الطلب (جرّب رقم طلب زبون آخر لإثبات 403)" style="min-width:300px">
      <button onclick="subscribeToInput()">متابعة الطلب لحظياً</button>
    </div>
    <div id="myOrders" class="orders-list"></div>
    <div id="actionMsg"></div>
  </div>

  <div class="card">
    <h2>3) حالة الطلب اللحظية (WebSocket: <code id="channelLabel">—</code>)</h2>
    <div id="wsStatus" class="muted" style="margin-bottom:10px">الحالة: غير متصل</div>
    <div id="orderBox" class="status-box" style="display:none">
      <div>
        <div style="font-size:18px;font-weight:700">طلب رقم #<span id="curOrderId">—</span></div>
        <div class="muted">الإجمالي: <span id="curOrderTotal">—</span> | آخر تحديث: <span id="curOrderUpdated">—</span></div>
      </div>
      <div>
        <span id="curOrderBadge" class="badge b-pending">pending</span>
      </div>
    </div>
    <div id="permAlert"></div>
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

let token = null;
let currentUser = null;
let ws = null;
let activeOrderId = null;

function wsBaseUrl() {
  if (REVERB_PUBLIC_URL) return REVERB_PUBLIC_URL.replace(/\/$/, '');
  const proto = location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${proto}//${location.hostname}:${REVERB_PORT}`;
}

function logEvent(msg) {
  const el = document.getElementById('eventLog');
  const div = document.createElement('div');
  div.textContent = `[${new Date().toLocaleTimeString()}] ${msg}`;
  el.prepend(div);
}

function showAlert(id, text, ok = false) {
  const el = document.getElementById(id);
  el.innerHTML = text ? `<div class="alert ${ok ? 'alert-ok' : 'alert-err'}">${escapeHtml(text)}</div>` : '';
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function setStatusBadge(status) {
  const badge = document.getElementById('curOrderBadge');
  badge.className = `badge b-${status}`;
  badge.textContent = status;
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

async function loadProducts() {
  const res = await api('/products?per_page=20');
  if (!res.ok || !res.json?.data) return;
  const sel = document.getElementById('productSelect');
  sel.innerHTML = res.json.data.map(p =>
    `<option value="${p.id}">#${p.id} — ${escapeHtml(p.name)} ($${p.price})</option>`
  ).join('');
}

async function fillAndLogin(email, password) {
  document.getElementById('email').value = email;
  document.getElementById('password').value = password;
  await login();
}

async function login() {
  const email = document.getElementById('email').value.trim();
  const password = document.getElementById('password').value;
  const res = await api('/auth/login', { method: 'POST', body: JSON.stringify({ email, password }) });
  if (!res.ok) {
    document.getElementById('authMsg').innerHTML = `<span style="color:var(--red)">فشل الدخول (${res.status}): ${escapeHtml(res.json?.error?.message || 'خطأ')}</span>`;
    return;
  }
  token = res.json.data.access_token;
  currentUser = res.json.data.user;
  document.getElementById('authMsg').innerHTML =
    `<span style="color:var(--green)">تم الدخول: ${escapeHtml(currentUser.name)} (${escapeHtml(currentUser.email)}) — الدور: ${escapeHtml(currentUser.role)}</span>`;
  logEvent(`Authenticated as ${currentUser.email} (role=${currentUser.role})`);
  await loadMyOrders();
  const initId = document.getElementById('orderIdInput').value;
  if (initId) await subscribeOrder(Number(initId));
}

async function loadMyOrders() {
  if (!token) return;
  const res = await api('/orders?per_page=10');
  if (!res.ok) return;
  const wrap = document.getElementById('myOrders');
  const orders = res.json?.data || [];
  if (!orders.length) {
    wrap.innerHTML = '<span class="muted">لا توجد طلبات بعد.</span>';
    return;
  }
  wrap.innerHTML = orders.map(o =>
    `<div class="order-pill" onclick="subscribeOrder(${o.id})">طلب #${o.id} — <span class="badge b-${o.status}">${o.status}</span> ($${o.total})</div>`
  ).join('');
}

async function createOrder() {
  if (!token) return showAlert('actionMsg', 'سجّل الدخول أولاً.');
  showAlert('actionMsg', '');
  const product_id = Number(document.getElementById('productSelect').value);
  const quantity = Number(document.getElementById('qty').value || 1);
  const t0 = performance.now();
  const res = await api('/orders', { method: 'POST', body: JSON.stringify({ items: [{ product_id, quantity }] }) });
  const ms = Math.round(performance.now() - t0);
  if (!res.ok) {
    return showAlert('actionMsg', `فشل إنشاء الطلب (${res.status}): ${res.json?.error?.message || ''}`);
  }
  const order = res.json.data;
  showAlert('actionMsg', `تم إنشاء الطلب #${order.id} فوراً خلال ${ms}ms (ونُشر حدث البريد في RabbitMQ بالخلفية).`, true);
  logEvent(`POST /orders => 201 Order #${order.id} in ${ms}ms`);
  document.getElementById('orderIdInput').value = order.id;
  await loadMyOrders();
  await subscribeOrder(order.id, order);
}

async function subscribeToInput() {
  const id = Number(document.getElementById('orderIdInput').value);
  if (!id) return showAlert('permAlert', 'أدخل رقم طلب صحيح.');
  await subscribeOrder(id);
}

async function subscribeOrder(orderId, prefetched = null) {
  if (!token) return showAlert('permAlert', 'سجّل الدخول أولاً.');
  showAlert('permAlert', '');
  activeOrderId = orderId;
  const channelName = `private-orders.${orderId}`;
  document.getElementById('channelLabel').textContent = channelName;
  document.getElementById('orderIdInput').value = orderId;

  const order = prefetched || (await (async () => {
    const r = await api(`/orders/${orderId}`);
    return r.ok ? r.json.data : null;
  })());

  if (order) {
    document.getElementById('orderBox').style.display = 'flex';
    document.getElementById('curOrderId').textContent = order.id;
    document.getElementById('curOrderTotal').textContent = `$${order.total}`;
    document.getElementById('curOrderUpdated').textContent = order.updated_at || order.created_at || '—';
    setStatusBadge(order.status);
  } else {
    document.getElementById('orderBox').style.display = 'none';
  }

  connectAndSubscribe(channelName);
}

function connectAndSubscribe(channelName) {
  if (ws) { try { ws.close(); } catch {} ws = null; }
  const url = `${wsBaseUrl()}/app/${encodeURIComponent(REVERB_KEY)}?protocol=7&client=js&version=8.4.0&flash=false`;
  document.getElementById('wsStatus').textContent = 'الحالة: جاري الاتصال بخادم WebSocket...';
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
      document.getElementById('wsStatus').textContent = 'الحالة: جاري التحقق من الهوية والصلاحية...';
      logEvent(`WS connected (socket_id=${socketId}), requesting /api/v1/broadcasting/auth for ${channelName}`);

      const authRes = await api('/broadcasting/auth', {
        method: 'POST',
        body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
      });

      if (!authRes.ok) {
        const code = authRes.json?.error?.code || authRes.status;
        const message = authRes.json?.error?.message || 'رفض الاشتراك';
        document.getElementById('wsStatus').innerHTML = `<span style="color:var(--red)">مرفوض (${authRes.status} ${escapeHtml(code)})</span>`;
        showAlert('permAlert', `تم رفض الاشتراك في ${channelName} — (${authRes.status} ${code}): ${message}`);
        logEvent(`AUTH REJECTED (${authRes.status} ${code}) for ${channelName}`);
        ws.close();
        return;
      }

      ws.send(JSON.stringify({
        event: 'pusher:subscribe',
        data: { channel: channelName, auth: authRes.json.auth },
      }));
      return;
    }
    if (msg.event === 'pusher_internal:subscription_succeeded') {
      document.getElementById('wsStatus').innerHTML = `<span style="color:var(--green)">متصل ومشترك لحظياً في ${escapeHtml(channelName)} ✅</span>`;
      showAlert('permAlert', `تم التحقق من صلاحيتك واشتراكك بنجاح في ${channelName}. بانتظار تحديثات المسؤول دون تحديث الصفحة...`, true);
      logEvent(`SUBSCRIBED to ${channelName}`);
      return;
    }
    if (msg.event === 'order.status_changed') {
      const data = typeof msg.data === 'string' ? JSON.parse(msg.data) : msg.data;
      logEvent(`EVENT order.status_changed: #${data.order_id} ${data.from} -> ${data.to}`);
      document.getElementById('orderBox').style.display = 'flex';
      document.getElementById('curOrderId').textContent = data.order_id;
      document.getElementById('curOrderUpdated').textContent = data.updated_at;
      setStatusBadge(data.to);
      const box = document.getElementById('orderBox');
      box.classList.remove('flash');
      void box.offsetWidth;
      box.classList.add('flash');
      showAlert('permAlert', `تحديث لحظي فوري: تغيرت حالة الطلب #${data.order_id} من ${data.from} إلى ${data.to}`, true);
      loadMyOrders();
    }
  };
  ws.onerror = () => {
    document.getElementById('wsStatus').innerHTML = '<span style="color:var(--red)">تعذر الاتصال بخادم WebSocket (تحقق من تشغيل reverb على المنفذ ' + REVERB_PORT + ')</span>';
  };
}

loadProducts();
</script>
</body>
</html>
