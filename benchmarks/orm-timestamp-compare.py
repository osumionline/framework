from __future__ import annotations

import argparse
import hashlib
import json
import math
import os
import statistics
import subprocess
import tempfile
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[1]
BENCHMARK = ROOT / "benchmarks/orm-timestamp.php"

OUTPUT = (
    ROOT
    / "benchmarks/results/ofw-10-orm-s01-optimization-linux.json"
)

REVISIONS = {
    "baseline": "b64b9de00f1f90972d272ecd3debec94774d42cf",
    "before": "3b373b32f37a27564ca549556e8639faa5cdcfae",
    "after": "0c60081f3a3f1723b8218eb6bac9b45eb319f50e",
}

PROFILES = {
    "baseline": ("baseline", 0),
    **{
        f"{state}-{precision}": (state, precision)
        for precision in (0, 3, 6)
        for state in ("before", "after")
    },
}

FIRST = list(PROFILES)
THIRD = FIRST[3:] + FIRST[:3]

ORDERS = [
    FIRST,
    FIRST[::-1],
    THIRD,
    THIRD[::-1],
]

MATCH_KEYS = (
    "scenario_version",
    "benchmark_sha256",
    "php_version",
    "php_sapi",
    "os",
    "opcache_cli_enabled",
    "uses_native_database",
    "timezone",
    "iterations_per_sample",
    "sample_count",
    "warmup_batches",
)

def git(*args: str) -> str:
    """Execute a Git command in the benchmark repository."""

    return subprocess.check_output(
        ["git", "-C", str(ROOT), *args],
        text=True,
    ).strip()

def sha256(path: Path) -> str:
    """Return the SHA-256 digest of a file."""

    return hashlib.sha256(path.read_bytes()).hexdigest()

def run_profile(
    name: str,
    snapshots: dict[str, Path],
    settings: tuple[int, int, int],
) -> dict[str, Any]:
    """Execute and validate one isolated PHP benchmark process."""

    state, precision = PROFILES[name]
    iterations, samples, warmup = settings

    snapshot = snapshots[state]

    env = dict(os.environ, XDEBUG_MODE="off")

    raw = subprocess.check_output(
        [
            "php",
            "-d",
            "opcache.enable_cli=0",
            "-d",
            "opcache.jit=disable",
            str(BENCHMARK),
            f"--framework-dir={snapshot}",
            f"--revision={REVISIONS[state]}",
            f"--precision={precision}",
            f"--iterations={iterations}",
            f"--samples={samples}",
            f"--warmup={warmup}",
            "--json",
        ],
        env=env,
        text=True,
    )

    report = json.loads(raw)

    if (
        report["framework_revision"] != REVISIONS[state]
        or report["framework_model_sha256"]
        != sha256(snapshot / "src/ORM/OModel.php")
        or report["benchmark_sha256"] != sha256(BENCHMARK)
        or report["timestamp_precision"] != precision
        or report["has_timestamp_precision"] != (state != "baseline")
        or report["uses_native_database"]
        or report["opcache_cli_enabled"]
        or report["scenario_version"] != "orm-s01-v1"
        or report["timezone"] != "UTC"
        or report["iterations_per_sample"] != iterations
        or report["sample_count"] != samples
        or report["warmup_batches"] != warmup
    ):
        raise RuntimeError(
            f"Unexpected benchmark metadata: {name}"
        )

    for result in report["results"].values():
        durations = result["samples_ns_per_op"]

        if len(durations) != samples or not all(
            math.isfinite(value) and value > 0
            for value in durations
        ):
            raise RuntimeError(
                f"Invalid benchmark samples: {name}"
            )

    return report

def summarize(
    rounds: list[dict[str, Any]],
) -> dict[str, Any]:
    """Compare process medians and paired changes across rounds."""

    reference = rounds[0]["runs"]["baseline"]
    scenarios = list(reference["results"])

    for round_data in rounds:
        for name, report in round_data["runs"].items():
            if (
                any(
                    report[key] != reference[key]
                    for key in MATCH_KEYS
                )
                or list(report["results"]) != scenarios
            ):
                raise RuntimeError(
                    f"Incompatible benchmark reports: {name}"
                )

    totals: dict[str, Any] = {}

    for scenario in scenarios:
        values = {
            name: [
                round_data["runs"][name]["results"][scenario][
                    "median_ns_per_op"
                ]
                for round_data in rounds
            ]
            for name in PROFILES
        }

        profiles: dict[str, Any] = {}

        for name, measurements in values.items():
            center = statistics.median(measurements)

            profiles[name] = {
                "median_ns_per_op": center,
                "round_medians_ns_per_op": measurements,
                "spread_percent": (
                    100
                    * (max(measurements) - min(measurements))
                    / center
                ),
            }

        def paired_change(
            after: str,
            before: str,
        ) -> dict[str, Any]:
            """Calculate relative changes within matching rounds."""

            changes = [
                100 * (a / b - 1)
                for a, b in zip(
                    values[after],
                    values[before],
                    strict=True,
                )
            ]

            return {
                "median_percent": statistics.median(changes),
                "round_changes_percent": changes,
                "faster_rounds": sum(
                    change < 0 for change in changes
                ),
            }

        totals[scenario] = {
            "profiles": profiles,
            "optimization": {
                str(precision): paired_change(
                    f"after-{precision}",
                    f"before-{precision}",
                )
                for precision in (0, 3, 6)
            },
            "after_vs_baseline": {
                str(precision): paired_change(
                    f"after-{precision}",
                    "baseline",
                )
                for precision in (0, 3, 6)
            },
        }

    return totals

def print_summary(summary: dict[str, Any]) -> None:
    """Print absolute timings, paired changes and measurement spread."""

    print("\n========== MEDIAN TIMES (us/op) ==========")

    print(
        f'{"Scenario":28}'
        + "".join(f"{name:>11}" for name in PROFILES)
    )

    for scenario, row in summary.items():
        print(
            f"{scenario:28}"
            + "".join(
                f'{row["profiles"][name]["median_ns_per_op"] / 1000:11.3f}'
                for name in PROFILES
            )
        )

    print("\n========== PAIRED OPTIMIZATION CHANGE (%) ==========")

    print(
        f'{"Scenario":28}'
        f'{"P0":>10}'
        f'{"P3":>10}'
        f'{"P6":>10}'
        f'{"P0/Base":>12}'
        f'{"P3/Base":>12}'
        f'{"P6/Base":>12}'
    )

    for scenario, row in summary.items():
        print(
            f"{scenario:28}"
            + "".join(
                f'{row["optimization"][str(p)]["median_percent"]:+10.2f}'
                for p in (0, 3, 6)
            )
            + "".join(
                f'{row["after_vs_baseline"][str(p)]["median_percent"]:+12.2f}'
                for p in (0, 3, 6)
            )
        )

    print("\n========== ROUND MEDIAN SPREAD (%) ==========")

    print(
        f'{"Scenario":28}'
        + "".join(f"{name:>11}" for name in PROFILES)
    )

    for scenario, row in summary.items():
        print(
            f"{scenario:28}"
            + "".join(
                f'{row["profiles"][name]["spread_percent"]:11.2f}'
                for name in PROFILES
            )
        )

def main() -> None:
    """Execute the complete multi-revision benchmark comparison."""

    parser = argparse.ArgumentParser()

    parser.add_argument(
        "--quick",
        action="store_true",
        help="Verify every profile without saving a benchmark report.",
    )

    args = parser.parse_args()

    if git("status", "--porcelain"):
        raise RuntimeError(
            "The benchmark repository must be clean."
        )

    if not args.quick and OUTPUT.exists():
        raise RuntimeError(
            f"Benchmark report already exists: {OUTPUT}"
        )

    settings = (
        (2, 1, 0)
        if args.quick
        else (1000, 21, 4)
    )

    orders = ORDERS[:1] if args.quick else ORDERS

    temp_root = Path(
        tempfile.mkdtemp(prefix="ofw-s01-compare-")
    )

    snapshots: dict[str, Path] = {}
    rounds: list[dict[str, Any]] = []

    try:
        for name, revision in REVISIONS.items():
            snapshot = temp_root / name

            git(
                "worktree",
                "add",
                "--detach",
                str(snapshot),
                revision,
            )

            snapshots[name] = snapshot

        for number, order in enumerate(orders, 1):
            runs: dict[str, Any] = {}

            for name in order:
                print(
                    f"Round {number}/{len(orders)}: {name}",
                    flush=True,
                )

                runs[name] = run_profile(
                    name,
                    snapshots,
                    settings,
                )

            rounds.append({
                "round": number,
                "order": order,
                "runs": runs,
            })

    finally:
        for snapshot in reversed(list(snapshots.values())):
            subprocess.run(
                [
                    "git",
                    "-C",
                    str(ROOT),
                    "worktree",
                    "remove",
                    str(snapshot),
                ],
                check=False,
            )

        try:
            temp_root.rmdir()
        except OSError:
            print(
                f"Temporary directory retained: {temp_root}"
            )

    summary = summarize(rounds)

    print_summary(summary)

    if args.quick:
        print("\nQuick check completed; no report saved.")
        return

    report = {
        "format_version": 1,
        "comparison_version": "orm-s01-optimization-v1",
        "revisions": REVISIONS,
        "harness_revision": git("rev-parse", "HEAD"),
        "comparison_sha256": sha256(Path(__file__)),
        "profiles": PROFILES,
        "rounds": rounds,
        "comparison": summary,
    }

    temporary = OUTPUT.with_suffix(".json.tmp")

    temporary.write_text(
        json.dumps(
            report,
            indent=2,
            allow_nan=False,
        ) + "\n",
        encoding="utf-8",
    )

    temporary.replace(OUTPUT)

    print(f"\nSaved: {OUTPUT}")

if __name__ == "__main__":
    main()
