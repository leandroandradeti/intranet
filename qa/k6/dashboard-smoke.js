import http from "k6/http";
import { check, sleep } from "k6";

export const options = {
  vus: Number(__ENV.K6_VUS || 5),
  duration: __ENV.K6_DURATION || "30s",
  thresholds: {
    http_req_failed: ["rate<0.01"],
    http_req_duration: ["p(95)<1500"],
  },
};

export default function () {
  const baseUrl = __ENV.K6_BASE_URL || "http://localhost/intranet";
  const response = http.get(`${baseUrl}/intranet_login.php`);

  check(response, {
    "login responde com sucesso": (res) => res.status === 200,
    "login possui formulário": (res) => res.body.includes('name="login"'),
  });

  sleep(1);
}
