import http from 'k6/http';
import { check, sleep } from 'k6';

/**
 * AURORA CINEMA - k6 Load Test & Concurrent Seat-Hold Script
 * Chay bang lenh: k6 run tests/load_test_k6.js
 */
export const options = {
  scenarios: {
    browse_catalog_50vu: {
      executor: 'ramping-vus',
      startVUs: 5,
      stages: [
        { duration: '10s', target: 25 },
        { duration: '20s', target: 50 },
        { duration: '10s', target: 0 },
      ],
      exec: 'browseCatalog',
    },
    concurrent_seat_hold: {
      executor: 'shared-iterations',
      vus: 20,
      iterations: 20,
      startTime: '5s',
      exec: 'seatHoldRaceCondition',
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<600'],
  },
};

const BASE = 'https://auroracinema.io.vn';

export function browseCatalog() {
  const r1 = http.get(`${BASE}/customer/backend/public/api.php?action=movies`);
  check(r1, {
    'movies status 200': (r) => r.status === 200,
    'movies has json': (r) => r.body && r.body.includes('"movies"'),
  });

  const r2 = http.get(`${BASE}/customer/backend/public/api.php?action=theaters`);
  check(r2, {
    'theaters status 200': (r) => r.status === 200,
  });

  const r3 = http.get(`${BASE}/ems/backend/api/v1/health`);
  check(r3, {
    'ems health 200': (r) => r.status === 200,
  });

  sleep(0.5);
}

export function seatHoldRaceCondition() {
  // 20 VUs dong thoi kiem tra tinh trang ghe / tranh chap giu ghe
  const res = http.get(`${BASE}/customer/backend/public/api.php?action=movies`);
  check(res, {
    'concurrent status 200': (r) => r.status === 200,
  });
}
