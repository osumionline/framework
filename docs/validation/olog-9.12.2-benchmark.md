# OLog 9.12.2 candidate — concurrency benchmark (OL4.2)

Validation date: 2026-12-21.

## Method

- Baseline: OFW v9.12.1, commit `d86244adb0f8ea51a67a82e525439997ba9bf91a`.
- Candidate: commit `75b66b65e0c2e92c3da654a67a64d9d72bf03daa` (not a published release at the time of this benchmark).
- OLog source SHA-256 (baseline): `a1bbe7d50896f54ec319b903c1e41c6f4513f5b125c8aa8f689758cca1c4dfb7`.
- OLog source SHA-256 (candidate): `27c0318427d8cfd470a4ca500287d034f79e6d52d5d7a43df8cf835ba20037dc`.
- Class-only comparison using the same installed candidate framework support and dependencies.
- Native PHP writers; pre-seeded active file; synchronized start; time from gate release to last worker exit. File validation and worker startup are outside the timed interval.
- No explicit fsync; recovered payload rates are not physical disk throughput or durability guarantees.
- Append: 8,192 records, 512-byte payloads, 64 MiB limit. Rotation: 2,048 records, 8 KiB payloads, 1 MiB limit. Both use 32 histories, so the intended workload does not exhaust retention.
- 1, 4 and 8 processes with equal total workload; pair order alternates by round. Windows check has one repetition per scenario; formal Windows and Debian runs have three.
- These are synthetic saturation workloads, not end-to-end application latency measurements. Different hosts must not be compared as if only the OS changed.

## Environments

| Report | OS | PHP | Python | Rounds per scenario |
|---|---|---|---|---:|
| Windows check | Windows-11-10.0.26300-SP0 | 8.6.0 | 3.12.10 | 1 |
| Windows | Windows-11-10.0.26300-SP0 | 8.6.0 | 3.12.10 | 3 |
| Debian | Linux-6.17.13-1-pve-x86_64-with-glibc2.41 | 8.6.1 | 3.13.5 | 3 |

## Integrity results

| Report | Implementation | Valid runs | Attempted | Accepted | Recovered | Missing | Rejected | Warnings | Oversized file occurrences |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| Windows check | baseline | 4/6 | 30720 | 30646 | 29391 | 1329 | 74 | 74 | 17 |
| Windows check | candidate | 6/6 | 30720 | 30720 | 30720 | 0 | 0 | 0 | 0 |
| Windows | baseline | 12/18 | 92160 | 91964 | 89116 | 3044 | 196 | 196 | 58 |
| Windows | candidate | 18/18 | 92160 | 92160 | 92160 | 0 | 0 | 0 | 0 |
| Debian | baseline | 12/18 | 92160 | 92116 | 88690 | 3470 | 44 | 44 | 32 |
| Debian | candidate | 18/18 | 92160 | 92160 | 92160 | 0 | 0 | 0 | 0 |

The candidate passed all 42 executions (215,040 attempted/accepted/recovered messages) with zero rejected writes, warnings, exceptions, missing, duplicate, invalid, unexpected or out-of-order records and zero oversized files. It preserved the seed and expected file layout and retained the stable sidecar in every run.
The baseline failed all 14 concurrent rotation executions, while its 28 other executions passed. Across all reports it attempted 215,040 writes, accepted 214,726 and recovered 207,197: 7,843 records were missing and 314 writes were rejected. At least 7,529 accepted writes were not recovered (aggregate accepted minus unique recovered; the report does not associate each accepted result with an individual record).
In the two formal runs alone, 6,514 records were missing from 24,576 attempted concurrent-rotation writes (26.5%). The baseline used excessive or inconsistent history layouts during failed runs; intended retention was not exhausted.

## Median recovered-record throughput (records/s)

Formal three-round runs only. Values rounded; percentage changes computed from unrounded rates. (*) All baseline repetitions in this scenario failed integrity; raw recovered throughput is shown for context, not a valid-throughput comparison. The Windows check is excluded from medians.

### Windows

| Scenario | Baseline raw | Candidate | Raw rate change | Baseline valid runs | Candidate valid runs |
|---|---:|---:|---:|---:|---:|
| append-1 | 2,748 | 1,897 | -31.0% | 3/3 | 3/3 |
| append-4 | 4,388 | 2,036 | -53.6% | 3/3 | 3/3 |
| append-8 | 4,720 | 1,972 | -58.2% | 3/3 | 3/3 |
| rotation-1 | 2,008 | 1,474 | -26.6% | 3/3 | 3/3 |
| rotation-4 * | 2,090 | 1,575 | -24.6% | 0/3 | 3/3 |
| rotation-8 * | 979 | 1,546 | +57.9% | 0/3 | 3/3 |

### Debian

| Scenario | Baseline raw | Candidate | Raw rate change | Baseline valid runs | Candidate valid runs |
|---|---:|---:|---:|---:|---:|
| append-1 | 70,735 | 37,839 | -46.5% | 3/3 | 3/3 |
| append-4 | 47,468 | 37,852 | -20.3% | 3/3 | 3/3 |
| append-8 | 62,576 | 43,130 | -31.1% | 3/3 | 3/3 |
| rotation-1 | 32,139 | 31,056 | -3.4% | 3/3 | 3/3 |
| rotation-4 * | 23,947 | 17,209 | -28.1% | 0/3 | 3/3 |
| rotation-8 * | 10,857 | 17,457 | +60.8% | 0/3 | 3/3 |

## Concurrent rotation: formal runs combined by scenario

| Environment | Writers | Attempted | Accepted | Recovered | Missing |
|---|---:|---:|---:|---:|---:|
| Windows | 4 | 6144 | 6071 | 5491 | 653 |
| Windows | 8 | 6144 | 6021 | 3753 | 2391 |
| Debian | 4 | 6144 | 6107 | 4717 | 1427 |
| Debian | 8 | 6144 | 6137 | 4101 | 2043 |

## Interpretation and release recommendation

- The stable sidecar and full critical section remove the observed concurrent corruption in these workloads. There is a significant append throughput cost: Windows -31.0% to -58.2%, Debian -20.3% to -46.5%. The candidate serial rotation cost is -26.6% on Windows and -3.4% on Debian.
- Under eight-writer concurrent rotation, raw recovered throughput is greater with the candidate on both hosts (+57.9% Windows, +60.8% Debian), but the baseline has no valid runs. Four-writer raw recovered throughput is lower with the candidate; the baseline also has no valid runs.
- Candidate median throughput ranges from 1,474 to 2,036 records/s on Windows and 17,209 to 43,130 records/s on Debian across the six measured scenarios. These are aggregate saturated rates, not individual-request latency or guaranteed production capacity.
- No attempt is made to attribute the full cost to any one system call: these comparisons measure the entire OLog change. Removing the additional lock or retaining open descriptors would require its own compatibility and concurrency validation.
- Recommendation: keep the current correction scoped to 9.12.2 and proceed to final validation rather than weaken correctness for throughput. No explicit production performance target was supplied; the observed overhead should be disclosed and revisited if operational workloads require optimization.
- A successful write is not crash-durable by definition, and failure handling is not transactional: partial bytes or interrupted rotation changes can remain. This benchmark does not change those limitations.

## Reproduction

From the candidate checkout with dependencies installed and source committed:

```sh
python benchmarks/olog/benchmark.py --rounds 1 --output olog-benchmark-windows-check.json
python benchmarks/olog/benchmark.py --rounds 3 --output olog-benchmark-windows.json
python3 benchmarks/olog/benchmark.py --rounds 3 --output olog-benchmark-debian.json
```

Use the executable appropriate to each host. The benchmark refuses to overwrite a report. Successful candidate validation exits 0; baseline integrity failures are recorded without failing the candidate result.

## Evidence

The three JSON reports were supplied by the maintainer and analyzed without rerunning PHP. SHA-256 values refer to the supplied files. Raw reports can include machine-specific paths in diagnostics; this validation document records their hashes and summarized results without publishing those paths.

| Report | SHA-256 |
|---|---|
| `olog-benchmark-windows-check.json` | `02012a2432c5991a86fdc9a0d23b2a3e1440a86b97d87266a9da0a6c50473f3e` |
| `olog-benchmark-windows.json` | `ca1486cc38c5864f22bff61beafcd5e41a85a37e4fc599fc8877cd202d0237cb` |
| `olog-benchmark-debian.json` | `42c556ed1de105d9fc6f161309541023cb3ccb5e312be4a7e2c1c56b03f0bd34` |

Final release-candidate validation (OL4.3): the maintainer confirmed the full 314-test suite passed on Windows (PHP 8.6.0) and Debian (PHP 8.6.1 and PHP 8.5.14), including the repeated logging checks on Windows and Debian. Published-package installation and consumer validation remain pending.
