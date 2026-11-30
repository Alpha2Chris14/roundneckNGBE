// k6 load test. Usage: BASE=https://staging-api.example.com k6 run loadtest/catalog-and-checkout.js
// Targets (adjust to your hardware): catalog p95 < 400ms at 200 req/s; 50 concurrent checkouts with 0 server errors.
// Needs: products seeded (php artisan db:seed --class=DemoSeeder) and the bank_transfer method + an active bank account.
import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE = __ENV.BASE || 'http://localhost:8080';
const API = `${BASE}/api/v1`;

export const options = {
  scenarios: {
    browse: { executor: 'constant-arrival-rate', rate: 200, timeUnit: '1s', duration: '2m', preAllocatedVUs: 100, maxVUs: 300, exec: 'browse' },
    checkout: { executor: 'ramping-vus', startVUs: 0, stages: [{ duration: '30s', target: 50 }, { duration: '1m', target: 50 }, { duration: '20s', target: 0 }], exec: 'checkout' },
  },
  thresholds: {
    'http_req_failed{scenario:browse}': ['rate<0.01'],
    'http_req_duration{scenario:browse}': ['p(95)<400'],
    'http_req_failed{scenario:checkout}': ['rate<0.02'],
  },
};

export function browse() {
  const list = http.get(`${API}/products?per_page=24`);
  check(list, { 'list 200': (r) => r.status === 200 });
  const first = list.json('data.0.slug');
  if (first) check(http.get(`${API}/products/${first}`), { 'detail 200': (r) => r.status === 200 });
  sleep(0.2);
}

export function checkout() {
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
  const list = http.get(`${API}/products?per_page=5&in_stock=1`);
  const slug = list.json('data.0.slug');
  const detail = http.get(`${API}/products/${slug}`);
  const variantId = detail.json('data.variants.0.id');

  const add = http.post(`${API}/cart/items`, JSON.stringify({ variant_id: variantId, quantity: 1 }), { headers });
  const token = add.headers['X-Cart-Token'];
  const h = { ...headers, 'X-Cart-Token': token };
  const address = { first_name: 'Load', last_name: 'Test', line1: '1 Test St', city: 'Lagos', country: 'NG', postal_code: '100001' };
  const rates = http.post(`${API}/checkout/shipping-rates`, JSON.stringify({ shipping_address: address }), { headers: h });
  const rateId = rates.json('data.0.id');
  const res = http.post(`${API}/checkout`, JSON.stringify({ email: `load+${__VU}-${__ITER}@example.com`, shipping_address: address, shipping_rate_id: rateId, payment_method: 'bank_transfer' }), { headers: h });
  // 422 insufficient_stock is a legitimate business answer under load; 5xx is not.
  check(res, { 'no server error': (r) => r.status < 500 });
  sleep(1);
}
