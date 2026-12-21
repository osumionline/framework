#!/usr/bin/env python3
"""Compare native OLog implementations using the same installed framework support."""

import argparse
import hashlib
import json
import platform
import re
import shutil
import statistics
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
WRITER = Path(__file__).with_name("writer.php")
BASELINE = "d86244adb0f8ea51a67a82e525439997ba9bf91a"
SOURCE = "src/Log/OLog.php"
SEED = b"OFW-BENCHMARK-SEED\n"
LIMIT = 1_048_576
RECORD = re.compile(
    rb"^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] - \[INFO\]"
    rb" - \[OLogBenchmark\] - \[writer\.php - \d+\]"
    rb" - BENCH worker=(\d+) seq=(\d+) payload=([A-Z]+)\n$"
)


def git(*args):
    """Read Git data without modifying the checkout."""
    return subprocess.check_output(["git", *args], cwd=ROOT)


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def scenarios():
    """Equal total workload for every process count within each mode."""
    for mode, total, payload, limit, histories in (
        ("append", 8192, 512, 64, 32),
        ("rotation", 2048, 8192, 1, 32),
    ):
        for workers in (1, 4, 8):
            yield {
                "name": f"{mode}-{workers}",
                "mode": mode,
                "workers": workers,
                "total": total,
                "per_worker": total // workers,
                "payload_bytes": payload,
                "limit_mib": limit,
                "histories": histories,
            }


def scan_logs(run, case):
    """Verify every retained record; these workloads never exhaust retention."""
    logs = run / "logs"
    indexed = {}
    unexpected_files = []
    for path in logs.glob("*.log"):
        match = re.fullmatch(r"olog-benchmark(?:_([1-9][0-9]*))?\.log", path.name)
        if not match:
            unexpected_files.append(path.name)
            continue
        index = int(match.group(1) or "0")
        indexed[index] = path

    sizes = {path.name: path.stat().st_size for path in indexed.values()}
    over = [name for name, size in sizes.items() if size > case["limit_mib"] * LIMIT]
    seen = set()
    last = {}
    duplicates = invalid = unexpected = unordered = seed_count = 0
    for index in sorted(indexed, reverse=True):
        with indexed[index].open("rb") as stream:
            for line in stream:
                if line == SEED:
                    seed_count += 1
                    if seen:
                        invalid += 1
                    continue
                match = RECORD.fullmatch(line)
                if not match:
                    invalid += 1
                    continue
                worker, sequence = int(match[1]), int(match[2])
                if not (1 <= worker <= case["workers"] and 1 <= sequence <= case["per_worker"]):
                    unexpected += 1
                    continue
                if match[3] != bytes([65 + worker % 26]) * case["payload_bytes"]:
                    invalid += 1
                    continue
                identity = (worker, sequence)
                if identity in seen:
                    duplicates += 1
                    continue
                if sequence <= last.get(worker, 0):
                    unordered += 1
                last[worker] = sequence
                seen.add(identity)

    missing = [
        f"{worker}:{sequence}"
        for worker in range(1, case["workers"] + 1)
        for sequence in range(1, case["per_worker"] + 1)
        if (worker, sequence) not in seen
    ]
    layout_valid = (
        bool(indexed)
        and sorted(indexed) == list(range(len(indexed)))
        and all(index <= case["histories"] for index in indexed)
        and all(sizes.values())
        and (len(indexed) == 1 if case["mode"] == "append" else len(indexed) > 1)
    )
    return {
        "recovered": len(seen),
        "missing": len(missing),
        "missing_examples": missing[:20],
        "duplicates": duplicates,
        "invalid": invalid,
        "unexpected": unexpected,
        "out_of_order": unordered,
        "seed_count": seed_count,
        "layout_valid": layout_valid,
        "oversized_files": over,
        "unexpected_files": unexpected_files,
        "file_sizes": sizes,
    }


def run_case(php, implementation, case, run, timeout, expect_lock):
    """Time the release-to-exit interval; validation runs after the clock stops."""
    run.mkdir()
    (run / "logs").mkdir()
    # Seed outside the timing interval to isolate append/rotation, not cold creation.
    (run / "logs" / "olog-benchmark.log").write_bytes(SEED)
    children = []
    results = []
    try:
        for worker in range(1, case["workers"] + 1):
            command = [
                php, "-d", "display_errors=stderr", "-d", "log_errors=0",
                "-d", "opcache.enable_cli=0", str(WRITER), str(implementation),
                str(run), str(worker), str(case["per_worker"]),
                str(case["payload_bytes"]), str(case["limit_mib"]),
                str(case["histories"]),
            ]
            with (run / f"stdout-{worker}").open("wb") as out, (run / f"stderr-{worker}").open("wb") as err:
                process = subprocess.Popen(command, cwd=ROOT, stdout=out, stderr=err)
            children.append((worker, process))

        deadline = time.monotonic() + min(timeout, 30)
        while not all((run / f"ready-{worker}").is_file() for worker, _ in children):
            for worker, process in children:
                if process.poll() is not None:
                    raise RuntimeError(f"Worker {worker} exited before readiness: " +
                                       (run / f"stderr-{worker}").read_text(errors="replace"))
            if time.monotonic() >= deadline:
                raise TimeoutError("Writer readiness timed out.")
            time.sleep(0.002)

        start = time.perf_counter()
        (run / "start").touch()
        deadline = time.monotonic() + timeout

        for worker, process in children:
            process.wait(timeout=max(0.001, deadline - time.monotonic()))
        elapsed = time.perf_counter() - start

        for worker, process in children:
            stderr = (run / f"stderr-{worker}").read_text(errors="replace")
            if process.returncode or stderr:
                raise RuntimeError(f"Worker {worker} exited {process.returncode}: {stderr}")
            result = json.loads((run / f"stdout-{worker}").read_text(encoding="utf-8"))
            if result["worker"] != worker or result["attempted"] != case["per_worker"]:
                raise RuntimeError(f"Invalid writer identity or attempted count: {result}")
            if result["accepted"] + result["rejected"] + result["exceptions"] != result["attempted"]:
                raise RuntimeError(f"Invalid writer totals: {result}")
            results.append(result)
    finally:
        for _, process in children:
            if process.poll() is None:
                process.kill()
        for _, process in children:
            process.wait()

    integrity = scan_logs(run, case)
    accepted = sum(result["accepted"] for result in results)
    rejected = sum(result["rejected"] for result in results)
    warnings = sum(result["warnings"] for result in results)
    exceptions = sum(result["exceptions"] for result in results)
    lock_exists = (run / "logs" / "olog-benchmark.log.lock").is_file()

    valid = (
        accepted == case["total"] and not rejected and not warnings and not exceptions
        and integrity["recovered"] == case["total"] and integrity["seed_count"] == 1
        and integrity["layout_valid"]
        and not any(integrity[key] for key in (
            "missing", "duplicates", "invalid", "unexpected", "out_of_order",
            "oversized_files", "unexpected_files"
        ))
        and (lock_exists if expect_lock else not lock_exists)
    )

    return {
        "seconds": elapsed,
        "attempted": case["total"],
        "accepted": accepted,
        "rejected": rejected,
        "warnings": warnings,
        "exceptions": exceptions,
        "accepted_per_second": accepted / elapsed,
        "recovered_per_second": integrity["recovered"] / elapsed,
        "recovered_payload_mib_per_second": integrity["recovered"] * case["payload_bytes"] / LIMIT / elapsed,
        "valid": valid,
        "stable_lock_exists": lock_exists,
        "integrity": integrity,
        "writers": results,
    }


def summarize(samples, cases):
    """Keep raw medians separate from integrity-qualified medians."""
    summary = []
    for case in cases:
        row = {"scenario": case["name"]}
        for version in ("baseline", "candidate"):
            group = [s for s in samples if s["scenario"] == case["name"] and s["version"] == version]
            valid = [s for s in group if s["valid"]]
            row[version] = {
                "completed": len(group),
                "valid": len(valid),
                "median_seconds_all": statistics.median(s["seconds"] for s in group) if group else None,
                "median_accepted_per_second_all": statistics.median(s["accepted_per_second"] for s in group) if group else None,
                "median_recovered_per_second_all": statistics.median(s["recovered_per_second"] for s in group) if group else None,
                "median_recovered_per_second_valid": statistics.median(s["recovered_per_second"] for s in valid) if valid else None,
                "median_payload_mib_per_second_valid": statistics.median(s["recovered_payload_mib_per_second"] for s in valid) if valid else None,
            }
        baseline = row["baseline"]["median_recovered_per_second_valid"]
        candidate = row["candidate"]["median_recovered_per_second_valid"]
        row["valid_rate_change_percent"] = (
            (candidate / baseline - 1) * 100
            if baseline and candidate is not None else None
        )
        summary.append(row)
    return summary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php", help="PHP CLI executable")
    parser.add_argument("--rounds", type=int, default=3)
    parser.add_argument("--timeout", type=int, default=120, help="Seconds per write wave")
    parser.add_argument("--output", type=Path, required=True, help="New JSON report path")
    args = parser.parse_args()
    if not 1 <= args.rounds <= 20 or not 1 <= args.timeout <= 600:
        parser.error("rounds must be 1..20 and timeout must be 1..600")
    if args.output.exists():
        parser.error("output already exists; choose a new path")
    if not (ROOT / "vendor" / "autoload.php").is_file():
        parser.error("Run composer install in the candidate checkout first.")
    if git("rev-parse", "v9.12.1^{commit}").decode().strip() != BASELINE:
        parser.error("The v9.12.1 tag does not match the confirmed baseline commit.")
    head = git("rev-parse", "HEAD").decode().strip()
    if git("status", "--porcelain", "--untracked-files=no", "--", "src", "composer.json", "composer.lock").strip():
        parser.error("Commit or restore framework source/dependency changes before benchmarking.")

    baseline = git("show", f"{BASELINE}:{SOURCE}")
    candidate = git("show", f"{head}:{SOURCE}")
    if baseline == candidate:
        parser.error("Candidate OLog is identical to the baseline.")
    php_info = json.loads(subprocess.check_output([
        args.php, "-r", "echo json_encode(['version'=>PHP_VERSION,'binary'=>PHP_BINARY,'os'=>PHP_OS_FAMILY]);"
    ], cwd=ROOT))
    cases = list(scenarios())
    report = {
        "schema": 1,
        "method": "OLog class-only comparison on shared candidate support and vendor; pre-seeded; no fsync",
        "platform": platform.platform(),
        "python": platform.python_version(),
        "php": php_info,
        "rounds": args.rounds,
        "baseline": {"commit": BASELINE, "sha256": sha256(baseline)},
        "candidate": {"commit": head, "sha256": sha256(candidate)},
        "scenarios": cases,
        "samples": [],
        "errors": [],
    }

    print(f"PHP {php_info['version']} | {php_info['os']} | candidate {head[:12]}", flush=True)
    try:
        with tempfile.TemporaryDirectory(prefix="ofw-olog-bench-") as temp:
            root = Path(temp)
            implementations = {}
            for version, data in (("baseline", baseline), ("candidate", candidate)):
                path = root / f"{version}.php"
                path.write_bytes(data)
                implementations[version] = path

            for case in cases:
                for round_number in range(1, args.rounds + 1):
                    # Alternate pair order to reduce systematic warm-cache bias.
                    versions = ("baseline", "candidate") if round_number % 2 else ("candidate", "baseline")
                    for version in versions:
                        run = root / f"{case['name']}-{round_number}-{version}"
                        sample = run_case(args.php, implementations[version], case, run, args.timeout, version == "candidate")
                        sample.update(scenario=case["name"], round=round_number, version=version)
                        report["samples"].append(sample)
                        shutil.rmtree(run)
                        print(
                            f"{case['name']:12} round={round_number} {version:9} "
                            f"{sample['seconds']:.3f}s accepted={sample['accepted']} "
                            f"recovered={sample['integrity']['recovered']} "
                            f"{sample['recovered_per_second']:.0f}/s "
                            f"{'PASS' if sample['valid'] else 'INVALID'}",
                            flush=True,
                        )
    except (Exception, KeyboardInterrupt) as error:
        report["errors"].append(f"{type(error).__name__}: {error}")
        print(report["errors"][-1], file=sys.stderr)

    report["summary"] = summarize(report["samples"], cases)
    expected_samples = len(cases) * args.rounds * 2
    report["candidate_passed"] = (
        not report["errors"] and len(report["samples"]) == expected_samples
        and all(s["valid"] for s in report["samples"] if s["version"] == "candidate")
    )
    with args.output.open("x", encoding="utf-8") as output:
        json.dump(report, output, indent=2, ensure_ascii=False)
        output.write("\n")

    print(f"Report: {args.output}")
    print("CANDIDATE PASS" if report["candidate_passed"] else "CANDIDATE FAIL")
    return 0 if report["candidate_passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
