#!/usr/bin/env python3
"""
AURORA CINEMA - Automated Live API, Security & Load QA Runner
Chạy kiểm thử trực tiếp (non-destructive) lên hệ thống triển khai thật tại https://auroracinema.io.vn/
Sử dụng 100% thư viện chuẩn Python (không cần cài thêm package).
"""
import concurrent.futures
import datetime
import json
import os
import ssl
import time
import urllib.error
import urllib.parse
import urllib.request

BASE_URL = "https://auroracinema.io.vn"
CTX = ssl.create_default_context()


def http_call(method, path, body=None, timeout=15):
    url = BASE_URL + path
    data = None
    headers = {"Accept": "application/json", "User-Agent": "AuroraCinema-QA-Runner/1.0"}
    if body is not None:
        data = json.dumps(body).encode("utf-8")
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    t0 = time.perf_counter()
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=CTX) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
            ms = round((time.perf_counter() - t0) * 1000)
            return resp.status, raw, ms, url
    except urllib.error.HTTPError as e:
        raw = e.read().decode("utf-8", errors="replace")
        ms = round((time.perf_counter() - t0) * 1000)
        return e.code, raw, ms, url
    except Exception as e:
        ms = round((time.perf_counter() - t0) * 1000)
        return 0, str(e), ms, url


def short_snippet(raw, limit=120):
    s = " ".join(raw.replace("\r", " ").replace("\n", " ").split())
    return s[:limit] + ("..." if len(s) > limit else "")


def run_suite():
    now_str = datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    results = []

    checks = [
        # (id, subsystem, name, method, path, body, expected_codes, validator)
        ("LIVE-CUST-01", "Customer", "Trang chủ Customer Website (SPA)", "GET", "/", None, [200], lambda c, r: "<html" in r.lower() or "<!doctype" in r.lower()),
        ("LIVE-CUST-02", "Customer", "API Danh sách phim (lọc phim khóa)", "GET", "/customer/backend/public/api.php?action=movies", None, [200], lambda c, r: '"movies"' in r),
        ("LIVE-CUST-03", "Customer", "API Danh sách cụm rạp & chi nhánh", "GET", "/customer/backend/public/api.php?action=theaters", None, [200], lambda c, r: '"theaters"' in r),
        ("LIVE-SEC-01", "Security", "Kiểm thử SQL Injection tại API Tìm kiếm phim", "GET", "/customer/backend/public/api.php?action=movie_search&q=" + urllib.parse.quote("' OR '1'='1"), None, [200, 400], lambda c, r: "sql syntax" not in r.lower() and "mysql" not in r.lower()),
        ("LIVE-TMS-01", "TMS", "Cổng Quản trị chuỗi rạp TMS (SPA)", "GET", "/tms/", None, [200], lambda c, r: "<html" in r.lower() or "<!doctype" in r.lower()),
        ("LIVE-TMS-02", "TMS", "Kiểm thử RBAC: Chặn truy cập kho phim TMS khi chưa đăng nhập", "GET", "/tms/backend/public/api.php?action=movies", None, [401, 403], lambda c, r: '"success":false' in r.replace(" ", "") or c in (401, 403)),
        ("LIVE-TMS-03", "TMS", "Kiểm thử bảo vệ API Khóa phim khi chưa có phiên Super Admin", "POST", "/tms/backend/public/api.php?action=movies-toggle-lock&id=23", {"locked": True}, [401, 403], lambda c, r: c in (401, 403)),
        ("LIVE-TMS-04", "TMS", "Kiểm thử bảo vệ API Quỹ lương Kế toán TMS khi chưa đăng nhập", "GET", "/tms/backend/public/api.php?action=ems-payrolls", None, [401, 403], lambda c, r: c in (401, 403)),
        ("LIVE-EMS-01", "EMS", "Cổng Quản lý Nhân sự EMS (SPA)", "GET", "/ems/", None, [200], lambda c, r: "<html" in r.lower() or "<!doctype" in r.lower()),
        ("LIVE-EMS-02", "EMS", "API Health Check hệ thống EMS & kết nối aurora_db", "GET", "/ems/backend/api/v1/health", None, [200], lambda c, r: '"status"' in r or '"ok"' in r.lower()),
        ("LIVE-EMS-03", "EMS", "Kiểm thử Đăng nhập EMS sai mật khẩu (chặn xác thực)", "POST", "/ems/backend/api/v1/auth/login", {"phone": "0988888888", "password": "wrong_password_qa"}, [400, 401, 403], lambda c, r: c in (400, 401, 403)),
        ("LIVE-EMS-04", "EMS", "API Danh sách nhân sự EMS đồng bộ aurora_db", "GET", "/ems/backend/api/v1/employees", None, [200], lambda c, r: '"data"' in r or "[" in r),
        ("LIVE-POS-01", "POS", "Cổng Bán vé tại quầy POS (SPA)", "GET", "/pos/", None, [200], lambda c, r: "<html" in r.lower() or "<!doctype" in r.lower()),
        ("LIVE-POS-02", "POS", "API POS Danh sách suất chiếu / phim tại quầy", "GET", "/pos/backend/public/api.php?resource=movies", None, [200, 401, 403], lambda c, r: c in (200, 401, 403)),
    ]

    for cid, sub, name, method, path, body, exp_codes, validator in checks:
        code, raw, ms, url = http_call(method, path, body)
        ok = (code in exp_codes) and validator(code, raw)
        results.append({
            "id": cid,
            "subsystem": sub,
            "name": name,
            "method": method,
            "url": url,
            "http": code,
            "ms": ms,
            "passed": ok,
            "snippet": short_snippet(raw, 110),
        })

    # Real Concurrent Load Test: 20 parallel requests to /customer/backend/public/api.php?action=movies
    load_url_path = "/customer/backend/public/api.php?action=movies"
    t_load_start = time.perf_counter()
    with concurrent.futures.ThreadPoolExecutor(max_workers=20) as ex:
        futs = [ex.submit(http_call, "GET", load_url_path) for _ in range(20)]
        load_res = [f.result() for f in futs]
    total_load_ms = round((time.perf_counter() - t_load_start) * 1000)
    ok_200 = sum(1 for c, _, _, _ in load_res if c == 200)
    latencies = sorted(ms for _, _, ms, _ in load_res)
    avg_ms = round(sum(latencies) / len(latencies)) if latencies else 0
    p95_ms = latencies[int(0.95 * (len(latencies) - 1))] if latencies else 0
    results.append({
        "id": "LIVE-LOAD-01",
        "subsystem": "Load Test",
        "name": "Kiểm thử tải đồng thời 20 luồng song song (Concurrent API Movies)",
        "method": "GET x20",
        "url": BASE_URL + load_url_path,
        "http": 200 if ok_200 == 20 else 500,
        "ms": avg_ms,
        "passed": ok_200 == 20,
        "snippet": f"{ok_200}/20 HTTP 200 OK | Avg: {avg_ms}ms | P95: {p95_ms}ms | Total wall: {total_load_ms}ms | Error rate: {round((20-ok_200)/20*100,1)}%",
    })

    passed = sum(1 for r in results if r["passed"])
    lines = [
        "=" * 88,
        f"AURORA CINEMA - LIVE QA VERIFICATION REPORT (EXECUTED AT {now_str})",
        f"Target Host : {BASE_URL}",
        f"Summary     : {passed}/{len(results)} PASSED ({round(passed/len(results)*100, 1)}%)",
        "=" * 88,
    ]
    for r in results:
        status = "PASS" if r["passed"] else "FAIL"
        lines.append(f"[{status}] {r['id']:12s} | {r['subsystem']:9s} | HTTP {r['http']:3d} | {r['ms']:4d} ms | {r['name']}")
        lines.append(f"       URL : {r['url']}")
        lines.append(f"       RESP: {r['snippet']}")
    lines.append("=" * 88)

    report_txt = "\n".join(lines)
    print(report_txt)

    out_dir = os.path.dirname(os.path.abspath(__file__))
    with open(os.path.join(out_dir, "qa_report_real.txt"), "w", encoding="utf-8") as f:
        f.write(report_txt + "\n")
    with open(os.path.join(out_dir, "qa_report_real.json"), "w", encoding="utf-8") as f:
        json.dump({"executed_at": now_str, "base_url": BASE_URL, "passed": passed, "total": len(results), "results": results}, f, ensure_ascii=False, indent=2)


if __name__ == "__main__":
    run_suite()
