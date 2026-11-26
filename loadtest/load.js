// Load test for requirement 5 (k6, https://k6.io — runs in Docker, nothing to install).
//
//   scripts/loadtest.sh                 500 requests
//   scripts/loadtest.sh core-api-2      500 requests, and core-api-2 is stopped in the middle
//
// What it does:
//   - logs in USERS customers (setup), so the per-user rate limit is not what we measure;
//   - sends REQUESTS requests at RATE per second (500 at 10/s = 50 s, time to stop a replica);
//   - the requests are what the apps really do: browse products, open one, list own orders;
//   - counts which replica answered each request (X-Served-By header) and every failure.

import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';
import exec from 'k6/execution';

const BASE = (__ENV.BASE_URL || 'http://nginx') + '/api/v1';
const TOTAL = Number(__ENV.REQUESTS || 500);
const RATE = Number(__ENV.RATE || 10);
const USERS = Number(__ENV.USERS || 20);
const REPLICAS = ['core-api-1', 'core-api-2', 'core-api-3'];

export const options = {
  scenarios: {
    traffic: {
      // Open model: a new request starts every 1/RATE s whether the previous ones finished or not,
      // like real users arriving. RATE × duration = TOTAL requests.
      executor: 'constant-arrival-rate',
      rate: RATE,
      timeUnit: '1s',
      // 1 ms shorter than TOTAL/RATE seconds: otherwise k6 also starts one request on the last tick (501).
      duration: `${Math.ceil((TOTAL * 1000) / RATE) - 1}ms`,
      preAllocatedVUs: 40,
      maxVUs: 200,
    },
  },
  // The goal for the proof: (almost) no failed request, even while a replica is stopped.
  // (These only mark the result as passed/failed; they never stop the test.)
  thresholds: {
    'checks{scenario:traffic}': ['rate>0.99'],
    'http_req_duration{scenario:traffic}': ['p(95)<2000'],
  },
  summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
};

const servedBy = Object.fromEntries(REPLICAS.map((r) => [r, new Counter(`served_by_${r.replace(/-/g, '_')}`)]));
const failures = new Counter('failed_requests');
const sent = new Counter('sent_requests');

export function setup() {
  const tokens = [];
  for (let i = 1; i <= USERS; i++) {
    const res = http.post(`${BASE}/auth/login`, JSON.stringify({ email: `loadtest${i}@shop.test`, password: 'LoadTest@123' }),
      { headers: { 'Content-Type': 'application/json', Accept: 'application/json' } });
    if (res.status === 200) tokens.push(res.json('access_token'));
  }
  if (tokens.length === 0) throw new Error('No load-test user could log in. Run: php artisan loadtest:users');

  const products = http.get(`${BASE}/products?per_page=50`, { headers: { Accept: 'application/json' } });
  const ids = (products.json('data') || []).map((p) => p.id);
  console.log(`setup: ${tokens.length} users logged in, ${ids.length} products`);
  return { tokens, ids };
}

export default function (data) {
  const n = exec.scenario.iterationInTest;
  const token = data.tokens[n % data.tokens.length];

  // A realistic mix: mostly browsing the catalogue (each listing also asks the inventory
  // service for the stock over gRPC), sometimes a product page, sometimes "my orders".
  const pick = n % 10;
  let url;
  let name;
  if (pick < 6) {
    url = `${BASE}/products?page=${1 + (n % 2)}&per_page=10`;
    name = 'GET /products';
  } else if (pick < 9) {
    url = `${BASE}/products/${data.ids[n % data.ids.length]}`;
    name = 'GET /products/{id}';
  } else {
    url = `${BASE}/orders`;
    name = 'GET /orders';
  }

  const res = http.get(url, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    tags: { name },
  });
  sent.add(1);

  const ok = check(res, { 'status is 200': (r) => r.status === 200 });
  const replica = res.headers['X-Served-By'];
  if (servedBy[replica]) servedBy[replica].add(1);

  if (!ok) {
    failures.add(1);
    // When and what failed: lines up with the moment a replica was stopped.
    console.warn(`${new Date().toISOString().slice(11, 23)} FAILED ${res.status || 'no response'} ${name} ${res.error || ''}`);
  }
}

// The result printed at the end: total, failures, latency, and the share of each replica.
export function handleSummary(data) {
  const m = data.metrics;
  const count = (key) => (m[key] ? m[key].values.count : 0);
  const total = count('sent_requests');
  const failed = count('failed_requests');
  const d = m['http_req_duration{scenario:traffic}'] || m.http_req_duration;

  const lines = [
    '',
    '================ Requirement 5 — load test result ================',
    `Requests sent      : ${total}`,
    `Failed             : ${failed} (${total ? ((failed / total) * 100).toFixed(2) : 0}%)`,
    `Response time (ms) : median ${d.values.med.toFixed(0)} | p95 ${d.values['p(95)'].toFixed(0)} | p99 ${d.values['p(99)'].toFixed(0)} | max ${d.values.max.toFixed(0)}`,
    '',
    'Answered by:',
    ...REPLICAS.map((r) => {
      const c = count(`served_by_${r.replace(/-/g, '_')}`);
      const pct = total ? (c / total) * 100 : 0;
      return `  ${r}  ${String(c).padStart(4)}  ${pct.toFixed(1).padStart(5)}%  ${'#'.repeat(Math.round(pct / 2))}`;
    }),
    '==================================================================',
    '',
  ];
  return { stdout: lines.join('\n') };
}
