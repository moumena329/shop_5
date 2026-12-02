import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

const BASE = __ENV.BASE || 'http://localhost:8000/api/v1';
const RATE = Number(__ENV.RATE || 40);
const DURATION = __ENV.DURATION || '45s';
const MAX_PRODUCT = Number(__ENV.MAX_PRODUCT || 2000);
const CATEGORIES = ['electronics', 'home', 'books', 'toys', 'sports', 'garden', 'beauty', 'stationery'];

const notModified = new Counter('http_304_responses');
const cacheHits = new Counter('x_cache_hits');
const cacheMisses = new Counter('x_cache_misses');

export const options = {
  scenarios: {
    products: {
      executor: 'constant-arrival-rate', exec: 'products',
      rate: RATE, timeUnit: '1s', duration: DURATION,
      preAllocatedVUs: 50, maxVUs: 400,
    },
    orders: {
      executor: 'constant-arrival-rate', exec: 'myOrders',
      rate: Math.max(1, Math.floor(RATE / 2)), timeUnit: '1s', duration: DURATION,
      preAllocatedVUs: 25, maxVUs: 400,
    },
  },
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
  thresholds: {
    http_req_failed: ['rate<0.05'],
    'http_req_duration{endpoint:products_list}': ['p(99)<600000'],
    'http_req_duration{endpoint:product_detail}': ['p(99)<600000'],
    'http_req_duration{endpoint:product_revalidate}': ['p(99)<600000'],
    'http_req_duration{endpoint:my_orders}': ['p(99)<600000'],
  },
};

export function setup() {
  const res = http.post(`${BASE}/auth/login`,
    JSON.stringify({ email: 'customer1@example.com', password: 'Customer@123' }),
    { headers: { 'Content-Type': 'application/json' } });
  if (res.status !== 200) {
    throw new Error(`login failed (${res.status}): run perf:seed --hot-users-only first`);
  }
  return { token: res.json('data.access_token') };
}

const rnd = (n) => 1 + Math.floor(Math.random() * n);

function header(res, name) {
  const wanted = name.toLowerCase();
  for (const k in res.headers) if (k.toLowerCase() === wanted) return res.headers[k];
  return null;
}

function trackCache(res) {
  const v = header(res, 'X-Cache');
  if (v === 'HIT') cacheHits.add(1);
  else if (v === 'MISS') cacheMisses.add(1);
}

export function products() {
  const roll = Math.random();

  if (roll < 0.4) {
    const cat = CATEGORIES[Math.floor(Math.random() * CATEGORIES.length)];
    const res = http.get(`${BASE}/products?category=${cat}&per_page=15&page=${rnd(5)}`,
      { tags: { endpoint: 'products_list' } });
    check(res, { 'list 200': (r) => r.status === 200 });
    trackCache(res);
  } else if (roll < 0.8) {
    const res = http.get(`${BASE}/products/${rnd(MAX_PRODUCT)}`, { tags: { endpoint: 'product_detail' } });
    check(res, { 'detail 200': (r) => r.status === 200 });
    trackCache(res);
  } else {
    const url = `${BASE}/products/${rnd(MAX_PRODUCT)}`;
    const first = http.get(url, { tags: { endpoint: 'product_detail' } });
    const etag = header(first, 'ETag');
    if (etag) {
      const second = http.get(url, { headers: { 'If-None-Match': etag }, tags: { endpoint: 'product_revalidate' } });
      check(second, { 'revalidate 304': (r) => r.status === 304 });
      if (second.status === 304) notModified.add(1);
    }
  }
}

export function myOrders(data) {
  const res = http.get(`${BASE}/orders?per_page=15&page=${rnd(20)}`, {
    headers: { Authorization: `Bearer ${data.token}` },
    tags: { endpoint: 'my_orders' },
  });
  check(res, { 'orders 200': (r) => r.status === 200 });
}
