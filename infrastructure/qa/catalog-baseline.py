"""TC-SRC-001. Point a loopback port at a disposable API with catalog-fixture.sql."""
import argparse
import http.client
import json
import math
import time
from concurrent.futures import ThreadPoolExecutor


def request(port, path, total):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    try:
        connection.request("GET", "/api/v1/search?" + path, headers={"Accept": "application/json"})
        response = connection.getresponse()
        body = json.loads(response.read())
        if response.status != 200 or body["meta"]["total"] != total or len(body["data"]) != min(20, total):
            raise ValueError("Unexpected status or fixture count")
        if any(not row["slug"].startswith("load-album-") for row in body["data"]):
            raise ValueError("Unexpected non-fixture result")
    finally:
        connection.close()


def run(port):
    request(port, "q=draft", 0)
    paths = ["q=album", "q=album&method=RTS&sort=name", "method=RTS&page=2"]
    for path in paths:
        request(port, path, 10000)

    def sample(index, due):
        request(port, paths[index % len(paths)], 10000)
        # Include waits for a worker, not just successful socket service time.
        return (time.monotonic() - due) * 1000

    with ThreadPoolExecutor(max_workers=32) as pool:
        for rate, seconds in [(10, 2), (25, 2), (50, 15)]:
            start = time.monotonic()
            futures = []
            for index in range(rate * seconds):
                due = start + index / rate
                time.sleep(max(0, due - time.monotonic()))
                futures.append(pool.submit(sample, index, due))
            times = sorted(future.result() for future in futures)
            p95 = times[math.ceil(len(times) * 0.95) - 1]
            print(f"{rate} RPS: {len(times)} valid responses, p95={p95:.1f} ms", flush=True)
            if rate == 50 and p95 > 400:
                raise SystemExit("Catalog latency exceeds the 400 ms budget")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--port", type=int, required=True)
    run(parser.parse_args().port)
