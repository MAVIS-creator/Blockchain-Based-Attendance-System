"""Rehearse the legacy BBAS HTTP submission path on localhost with disposable data."""
import argparse
import asyncio
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
from hashlib import sha256
import http.client
import json
import math
import os
from pathlib import Path
import shutil
import signal
import socket
import subprocess
from threading import Event, Thread
from secrets import token_hex
import time
from urllib.parse import urlencode

COURSE = "Synthetic Classroom"
SHARED_IP = "198.51.100.55"


def configure(storage, action):
    status = storage / "admin" / "status.json"
    status.write_text(json.dumps({
        "checkin": action == "checkin",
        "checkout": action == "checkout",
        "end_time": int(time.time()) + 600,
    }), encoding="utf-8")


def call(port, path, values=None):
    headers = {"User-Agent": "SmartAttendance-Rehearsal/1.0", "X-Forwarded-For": SHARED_IP}
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=45)
    try:
        if values is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        connection.request("GET" if values is None else "POST", path, urlencode(values) if values is not None else None, headers)
        response = connection.getresponse()
        return response.status, json.load(response)
    finally:
        connection.close()


@contextmanager
def server(source, storage, php, workers):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    inherited = {"PATH", "PATHEXT", "SYSTEMROOT", "WINDIR", "COMSPEC", "LD_LIBRARY_PATH"}
    environment = {name: value for name, value in os.environ.items() if name.upper() in inherited}
    environment.update({
        "STORAGE_PATH": str(storage), "APP_ENV": "testing", "APP_DEBUG": "false",
        "TRUSTED_PROXY_CIDRS": "127.0.0.1/32",
        "BBAS_ASYNC_POST_SUBMIT": "1", "HYBRID_MODE": "false",
        "TEMP": str(storage), "TMP": str(storage), "TMPDIR": str(storage),
    })
    if workers > 1:
        if os.name != "posix":
            raise ValueError("Concurrent PHP CLI workers require a POSIX host")
        environment["PHP_CLI_SERVER_WORKERS"] = str(workers)
    with (storage / "server.log").open("ab") as output:
        proc = subprocess.Popen(
            [php, "-d", "display_errors=0", "-S", f"127.0.0.1:{port}", "-t", str(source)],
            cwd=source, env=environment, stdout=output, stderr=output,
            start_new_session=os.name == "posix",
        )
        try:
            for _ in range(60):
                try:
                    code, _ = call(port, "/public_context_api.php")
                    if code == 200:
                        break
                except (OSError, ValueError, http.client.HTTPException):
                    pass
                if proc.poll() is not None:
                    raise RuntimeError("PHP rehearsal server exited during startup")
                time.sleep(0.1)
            else:
                raise RuntimeError("PHP rehearsal server did not become ready")
            yield port, proc.pid
        finally:
            if proc.poll() is None:
                if os.name == "posix":
                    os.killpg(proc.pid, signal.SIGTERM)
                else:
                    proc.terminate()
            proc.wait(timeout=10)


def identity(number, action):
    matric = str(2026000000 + number)
    visit = sha256(f"visitor:{matric}".encode()).hexdigest()
    token = sha256(f"token:{matric}".encode()).hexdigest()[:32]
    return {"name": f"Synthetic Student {number}", "matric": matric,
            "fingerprint": f"{visit}_{token}", "action": action, "course": COURSE}


def submit(port, value):
    started = time.monotonic()
    try:
        code, payload = call(port, "/submit.php", value)
        result = classify(code, payload)
    except (OSError, ValueError, http.client.HTTPException) as error:
        result = type(error).__name__
    return result, (time.monotonic() - started) * 1000


def classify(code, payload):
    if code == 200 and payload.get("ok") is True:
        return "accepted"
    if payload.get("code") or payload.get("error"):
        return payload.get("code") or payload["error"]
    if code == 200 and "has already submitted" in str(payload.get("message")):
        return "DUPLICATE"
    if code == 200 and "without checking in first" in str(payload.get("message")):
        return "NO_CHECKIN"
    return f"HTTP_{code}"


async def simultaneous_phase(port, action, count):
    # All clients prepare their payloads before the gate releases TCP attempts.
    ready = asyncio.Queue()
    gate = asyncio.Event()

    async def client(number):
        body = urlencode(identity(number, action)).encode("ascii")
        request = (
            "POST /submit.php HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n"
            f"User-Agent: SmartAttendance-Rehearsal/1.0\r\nX-Forwarded-For: {SHARED_IP}\r\n"
            f"Content-Type: application/x-www-form-urlencoded\r\nContent-Length: {len(body)}\r\n\r\n"
        ).encode("ascii") + body
        ready.put_nowait(None)
        await gate.wait()
        started = time.monotonic()
        writer = None
        try:
            async with asyncio.timeout(60):
                reader, writer = await asyncio.open_connection("127.0.0.1", port)
                writer.write(request)
                await writer.drain()
                headers, _, payload = (await reader.read()).partition(b"\r\n\r\n")
                code = int(headers.split(b" ", 2)[1])
                outcome = classify(code, json.loads(payload))
        except (OSError, ValueError, IndexError) as error:
            outcome = type(error).__name__
        finally:
            if writer is not None:
                writer.close()
        return outcome, (time.monotonic() - started) * 1000

    tasks = [asyncio.create_task(client(number)) for number in range(count)]
    for _ in tasks:
        await ready.get()
    started = time.monotonic()
    gate.set()
    results = await asyncio.gather(*tasks)
    return summarize(action, results, time.monotonic() - started) | {"simultaneous_clients": count}


def summarize(phase, results, elapsed):
    times = sorted(latency for _, latency in results)
    counts = dict(Counter(result for result, _ in results))
    return {
        "phase": phase, "requests": len(times), "outcomes": counts,
        "p50_ms": round(times[math.ceil(len(times) * .50) - 1], 1),
        "p95_ms": round(times[math.ceil(len(times) * .95) - 1], 1),
        "p99_ms": round(times[math.ceil(len(times) * .99) - 1], 1),
        "requests_per_second": round(len(times) / elapsed, 2),
        "error_rate": round((len(times) - counts.get("accepted", 0)) / len(times), 4),
    }


def phase(port, action, count, concurrency):
    if concurrency is None:
        return asyncio.run(simultaneous_phase(port, action, count))
    started = time.monotonic()
    with ThreadPoolExecutor(max_workers=concurrency) as executor:
        results = list(executor.map(lambda n: submit(port, identity(n, action)), range(count)))
    return summarize(action, results, time.monotonic()-started)


def measured_phase(port, process_group, action, count, concurrency):
    if not Path("/proc/self/stat").is_file():
        return phase(port, action, count, concurrency) | {"php_process_metrics": None}

    stop = Event()
    cpu_ticks = {}
    peak_rss = 0
    page_size = os.sysconf("SC_PAGE_SIZE")

    def sample():
        nonlocal peak_rss
        rss = 0
        for stat in Path("/proc").glob("[0-9]*/stat"):
            try:
                fields = stat.read_text().rsplit(")", 1)[1].split()
            except (OSError, IndexError):
                continue
            if int(fields[2]) == process_group:
                cpu_ticks[stat.parent.name] = int(fields[11]) + int(fields[12])
                rss += int(fields[21]) * page_size
        peak_rss = max(peak_rss, rss)

    def poll():
        while not stop.wait(.1):
            sample()

    sample()
    baseline = sum(cpu_ticks.values())
    sampler = Thread(target=poll)
    sampler.start()
    try:
        evidence = phase(port, action, count, concurrency)
    finally:
        stop.set()
        sampler.join()
    sample()
    return evidence | {"php_process_metrics": {
        "cpu_seconds": round((sum(cpu_ticks.values()) - baseline) / os.sysconf("SC_CLK_TCK"), 3),
        "peak_sum_rss_bytes": peak_rss,
    }}


def persisted(storage):
    history = []
    for path in (storage / "logs").glob("????-??-??.log"):
        for line in path.read_text(encoding="utf-8").splitlines():
            fields = [field.strip() for field in line.split("|")]
            if len(fields) >= 9 and fields[8] == COURSE:
                history.append((fields[1], fields[2]))
    chain_file = storage / "secure_logs" / "attendance_chain.json"
    chain = json.loads(chain_file.read_text(encoding="utf-8")) if chain_file.is_file() else []
    prior = None
    chain_valid = True
    hashes = {}
    for block in chain:
        fields = {key: value for key, value in block.items() if key != "hash"}
        expected_hash = sha256((json.dumps(fields, sort_keys=True, separators=(",", ":")) + (prior or "")).encode()).hexdigest()
        chain_valid &= block["prevHash"] == prior and block["hash"] == expected_hash
        prior = block["hash"]
        hashes[str(block["matric"]), block["action"]] = prior
    queue_file = storage / "logs" / "post_submit_jobs.jsonl"
    jobs = [json.loads(line) for line in queue_file.read_text(encoding="utf-8").splitlines()] if queue_file.is_file() else []
    queue = Counter((str(job["matric"]), job["action"]) for job in jobs if job.get("course") == COURSE)
    chain_counts = Counter((str(block["matric"]), block["action"]) for block in chain if block.get("course") == COURSE)
    queue_valid = all(job["chain_hash"] == hashes.get((str(job["matric"]), job["action"])) for job in jobs)
    return Counter(history), chain_counts, queue, chain_valid and queue_valid


def run(source, storage, php, workers, concurrency, count):
    (storage / "admin" / "courses").mkdir(parents=True)
    (storage / "admin" / "settings.json").write_text('{"require_fingerprint_match":true}', encoding="utf-8")
    (storage / "admin" / "courses" / "active_course.json").write_text(json.dumps({"course": COURSE}), encoding="utf-8")
    configure(storage, "checkin")
    with server(source, storage, php, workers) as (port, process_group):
        checkin = measured_phase(port, process_group, "checkin", count, concurrency)
        duplicate, _ = submit(port, identity(0, "checkin"))
    checkin_disk, checkin_chain, checkin_queue, checkin_valid = persisted(storage)
    configure(storage, "checkout")
    if count >= 450:
        # Allow a real classroom interval for the default shared-IP burst window.
        time.sleep(11)
    with server(source, storage, php, workers) as (port, process_group):
        prerequisites, _ = submit(port, identity(count + 1, "checkout"))
        checkout = measured_phase(port, process_group, "checkout", count, concurrency)
    log, chain, queue, chain_valid = persisted(storage)
    expected = Counter((identity(n, action)["matric"], action)
                       for action in ("checkin", "checkout") for n in range(count))
    expected_checkin = Counter({key: value for key, value in expected.items() if key[1] == "checkin"})
    evidence = {
        "class_size": count, "phases": [checkin, checkout],
        "duplicate_checkin": duplicate, "checkout_without_checkin": prerequisites,
        "stored_log_entries": sum(log.values()), "stored_chain_entries": sum(chain.values()),
        "queued_jobs": sum(queue.values()),
        "missing_durable_submissions": sum((expected - log).values()),
        "unexpected_durable_submissions": sum((log - expected).values()),
        "checkin_survived_restart": checkin_valid and checkin_disk == checkin_chain == checkin_queue == expected_checkin,
        "exact_log_chain_and_queue_records": chain_valid and log == chain == queue == expected,
    }
    evidence["passed"] = (
        checkin["outcomes"] == checkout["outcomes"] == {"accepted": count}
        and duplicate == "DUPLICATE"
        and prerequisites == "NO_CHECKIN"
        and evidence["checkin_survived_restart"] and evidence["exact_log_chain_and_queue_records"]
    )
    return evidence


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, required=True, help="Clean BBAS source without any .env files")
    parser.add_argument("--scratch-root", type=Path, required=True)
    parser.add_argument("--counts", nargs="+", type=int, default=[50, 150, 300, 500, 800])
    parser.add_argument("--workers", type=int, default=1)
    parser.add_argument("--concurrency", type=int, default=32)
    parser.add_argument("--simultaneous", action="store_true", help="Release every client in each tier together (Python 3.11+)")
    args = parser.parse_args()
    source, scratch = args.source.resolve(), args.scratch_root.resolve()
    if not (source / "submit.php").is_file() or any((source / name).exists() for name in (".env", ".env.local")):
        parser.error("Use an isolated archival checkout with no .env files")
    if source == scratch or source in scratch.parents or any(scratch.is_relative_to(Path(p)) for p in ("/srv/bbas/data", "/srv/bbas/releases")):
        parser.error("Scratch directory must be separate from source and production data")
    if not args.counts or any(not 1 <= count <= 800 for count in args.counts) or not 1 <= args.workers <= 8 or not 1 <= args.concurrency <= 64:
        parser.error("Use 1â€“800 identities, 1â€“8 PHP workers and 1â€“64 concurrent clients")
    php = shutil.which("php")
    if php is None:
        parser.error("PHP CLI unavailable")
    passed = True
    for count in args.counts:
        location = scratch / ("bbas-classroom-" + token_hex(8))
        location.mkdir()
        try:
            result = run(source, location, php, args.workers, None if args.simultaneous else args.concurrency, count)
            print(json.dumps(result), flush=True)
            passed &= result["passed"]
        finally:
            shutil.rmtree(location)
    return 0 if passed else 1


if __name__ == "__main__":
    raise SystemExit(main())
