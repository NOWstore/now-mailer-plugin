#!/usr/bin/env python3
"""Host-side JSON helpers for the delivery harness (no host PHP assumed).

Subcommands:
  get FILE KEY...                     print scalar value (empty if missing)
  annotate RESULT SEED T0MS T1MS COUNT DELAY RATE SITE
  dupcheck CAPTURE_DIR                print 1 if any recipient captured >1x else 0
  ratecheck FILE EXPECTED RATE        exit 1 if first->last elapsed breaks rate ceiling
  summarize RESULTS_DIR               true medians per site (mirrors old summarize.php)
"""
import glob
import json
import os
import statistics
import sys


def load(path):
    with open(path) as fh:
        return json.load(fh)


def main(argv):
    if len(argv) < 2:
        print(__doc__)
        return 2
    cmd = argv[1]

    if cmd == "get":
        data = load(argv[2])
        for key in argv[3:]:
            data = data.get(key) if isinstance(data, dict) else None
        print("" if data is None else data)
        return 0

    if cmd == "annotate":
        result_f, seed_f = argv[2], argv[3]
        t0, t1 = int(argv[4]), int(argv[5])
        count, delay, rate, site = int(argv[6]), int(argv[7]), int(argv[8]), argv[9]
        j = load(result_f)
        seed = load(seed_f)
        j["seed_started_at"] = seed.get("seed_started_at")
        j["seed_finished_at"] = seed.get("seed_finished_at")
        j["confirm_to_first_s"] = (
            round(j["first_at"] - seed["seed_finished_at"], 3)
            if j.get("first_at") is not None and seed.get("seed_finished_at")
            else None
        )
        j["wall_s"] = (t1 - t0) / 1000
        j["count_requested"] = count
        j["delay_ms"] = delay
        j["rate_configured"] = rate
        j["site"] = site
        with open(result_f, "w") as fh:
            json.dump(j, fh, indent=2)
        print(
            "unique={} first->last={}s rate={} wall={}s dup={} confirm_to_first={}s".format(
                j.get("unique_recipients"), j.get("elapsed_first_to_last_s"),
                j.get("rate_first_to_last_per_s") or "", j["wall_s"],
                j.get("duplicate_recipients"), j.get("confirm_to_first_s") or "",
            )
        )
        return 0

    if cmd == "dupcheck":
        counts = {}
        for path in glob.glob(os.path.join(argv[2], "capture-*.jsonl")):
            with open(path) as fh:
                for line in fh:
                    line = line.strip()
                    if not line:
                        continue
                    rec = json.loads(line)
                    for to in rec.get("to") or []:
                        counts[to] = counts.get(to, 0) + 1
        print(1 if any(v > 1 for v in counts.values()) else 0)
        return 0

    if cmd == "ratecheck":
        j = load(argv[2])
        expected, rate = int(argv[3]), int(argv[4])
        minimum = (expected - 1) / rate * 0.9
        elapsed = j.get("elapsed_first_to_last_s") or 0
        if elapsed < minimum:
            print(f"FAIL rate ceiling exceeded: elapsed {elapsed} < {minimum}", file=sys.stderr)
            return 1
        return 0

    if cmd == "summarize":
        by_site = {}
        for path in glob.glob(os.path.join(argv[2], "bench-*.json")):
            try:
                j = load(path)
            except (ValueError, OSError):
                continue
            if isinstance(j, dict) and "site" in j:
                by_site.setdefault(j["site"], []).append(j)

        def med(runs, key):
            vals = [r[key] for r in runs if isinstance(r.get(key), (int, float))]
            return statistics.median(vals) if vals else None

        def fmt(v, digits=3):
            return "n/a" if v is None else round(v, digits)

        for site, runs in by_site.items():
            print(
                f"{site} runs={len(runs)} median_rate_first_to_last_per_s={fmt(med(runs, 'rate_first_to_last_per_s'))} "
                f"median_elapsed_s={fmt(med(runs, 'elapsed_first_to_last_s'), 1)} "
                f"median_wall_s={fmt(med(runs, 'wall_s'), 1)} "
                f"median_confirm_to_first_s={fmt(med(runs, 'confirm_to_first_s'))}"
            )
            for r in runs:
                print(
                    "  run={} unique={} dup={} elapsed={}s wall={}s confirm_to_first={}s seed_finished={}".format(
                        r.get("run", "?"), r.get("unique_recipients", -1),
                        r.get("duplicate_recipients", -1), r.get("elapsed_first_to_last_s", "?"),
                        r.get("wall_s", "?"), r.get("confirm_to_first_s") or "n/a",
                        r.get("seed_finished_at") or "n/a",
                    )
                )
        if "new" in by_site and "fluent" in by_site:
            print("Compare medians: flag if new median lags fluent median by >10% (plan release gate).")
        return 0

    print(f"unknown subcommand: {cmd}", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv))
