# Delivery integration harness (isolated, capture-only)

Real-process acceptance harness for `docs/campaign-delivery-plan.md`. It runs
three disposable WordPress sites — **new** (working tree), **old** (explicit
snapshot from `DELIVERY_OLD_NOW_SRC`, dir or zip; default
`dist/now-mailer-1.3.1.zip` — never a git tree, since `plugins/` is
gitignored here), **fluent** (FluentCRM 3.3.1 from `plugins/fluent-crm`)
— on one internal Docker network with no egress. All mail is intercepted by
`fixtures/mu-plugins/delivery-capture.php` (`pre_wp_mail` → JSONL capture, then
an optional fixed delay); outbound HTTP to any non-site host is rejected by
the same mu-plugin. Nothing can send real mail and nothing leaves the
`isolated` network; web ports are published on host loopback only.

Images (already local): `wordpress:latest` (Apache sites), `wordpress:cli-php8.3`
(one-off wp-cli/worker containers), `mariadb:10.11` (one DB server, three
databases: `delivery_new`, `delivery_old`, `delivery_fluent`).

Column contract: the new engine's per-row delivery-boundary column is
**`dispatch_phase`** (`NULL` legacy → `claimed` → `dispatching`). The harness
only observes it (report histograms, interruption polling) and never writes
engine semantics itself, except to expire leases between kill and recovery.

## Setup (once per cold checkout)

Host prerequisites: Docker + `python3` (all host-side JSON parsing goes through
`scripts/hostjson.py`; no host PHP is assumed). PHP only runs in containers.

```bash
cd plugins/now-mailer/tests/integration/delivery
DELIVERY_OLD_NOW_SRC=/path/to/now-mailer-1.3.1.zip ./scripts/prepare.sh
                         # pristine per-site WP core copies (source site's dev
                         # plugins/mu-plugins/uploads excluded; DELIVERY_WP_CORE_SRC
                         # override) + explicit old snapshot materialized to .work/old-now
./scripts/up.sh          # mariadb + 3 wp installs + plugin activation + fluent rate pin
```

`up.sh` is idempotent. Ports: new `127.0.0.1:18081`, old `:18082`, fluent
`:18083` (inspection only; site URLs inside containers are `http://wp-<slug>`
so loopback wakes resolve). Teardown: `./scripts/down.sh` (keeps `.work/`),
`./scripts/down.sh --destroy` (cold rebuild next time).

## Scaled smoke (minutes)

```bash
./scripts/counts.sh                                  # 0/1/20/21/50/51 + rate 1/3/15, loopback-wake-only
./scripts/bench.sh --count 51 --runs 1 --only new    # quick throughput sanity
./scripts/bench.sh --count 51 --runs 1 --only fluent
./scripts/interruption.sh                            # claimed / dispatching / accepted SIGKILL phases
./scripts/replay.sh                                  # kill-after-capture + double recovery
./scripts/upgrade-downgrade.sh                       # old snapshot -> worktree -> old snapshot, one DB
```

## Full acceptance benchmark (the 7,500 cell)

```bash
# 7,500 rows, fixed 100 ms capture delay, 5/s effective rate,
# new vs FluentCRM 3.3.1, 3 runs each. Theoretical 25 min/run at 5/s.
./scripts/bench.sh                                   # = --count 7500 --runs 3 --delay-ms 100 --rate 5
cat results/bench-summary.txt                        # medians; release gate: new median
                                                     # must not lag fluent median by >10%
```

Per-run evidence lands in `results/bench-<site>-r<n>.json` (unique/duplicate
recipients, first→last elapsed, first→last rate, wall time, DB status and
`dispatch_phase` histograms). Theoretical floor at 5/s with 100 ms transport:
(7500−1)/5 ≈ 25 min first→last; the plan's adoption target is ≥4.5/s sustained
in a healthy continuation environment. Confirm→first-delivery is visible from
capture timestamps minus seed time recorded by the run.

Fluent effective rate: `DELIVERY_FLUENT_EFFECTIVE_RATE` (default 5) —
`emails_per_second = effective+3` (Fluent subtracts 3, floor 4) plus
`fixtures/mu-plugins/delivery-fluent-rate.php` pinning
`fluent_crm/global_email_limit_per_second` to the same env value. NOW cells
configure the matching effective rate via `email_throttle_per_second`.

Budgets/env normalization (HARNESS-4/5/6): `up.sh` bakes
`DELIVERY_TRANSPORT_DELAY_MS` (default 100) into the web containers
(--force-recreate) so Apache loopback/cron paths see the same delay as
worker processes; every drain/poll loop is progress-checked in ≤60s windows
(`DELIVERY_BUDGET_S`). `wp_site()` forwards DELIVERY_RATE/BATCH/delay/rate env
into cli containers explicitly. `bench.sh` enforces a completeness gate
(unique == count, duplicates == 0, DB remaining == 0, else exit 1) and
records seed timestamps: results carry `seed_started_at`, `seed_finished_at`
and `confirm_to_first_s` (first capture − seed finish); `hostjson.py summarize` (host python3; no host PHP assumed anywhere)
reports true medians of rate/elapsed/wall/confirm-to-first. Drains are
loopback-only (container → `wp-<slug>`); host loopback ports are inspection
only. `reset-site.sh` clears scheduled hooks and any wake options/transients
plus the configured throttle/batch settings.

## What each script proves

| Script | Plan cell |
|---|---|
| `counts.sh` | 0/1/20/21/50/51 drained in-request across batches (no per-batch cron wait); future row never early; rates 1/3/15 hold across batches/wakes |
| `bench.sh` | 7,500 @100 ms/5 eff., new vs old vs Fluent, 3-run median, measured results |
| `interruption.sh` | Three distinct modes with poll assertions: claimed (0 captures, kill after claim), dispatching (`DELAY_BEFORE_CAPTURE` in-flight, 0 captures), accepted (`KILL_AFTER_CAPTURE` self-kill after provider flush, ≥1 capture); per-row recovery, never twice |
| `replay.sh` | Recovery replayed twice: no second delivery, state stable |
| `upgrade-downgrade.sh` | old snapshot→worktree adds `dispatch_phase` without touching IDs/receipts; legacy stale `sending` (NULL phase) → `unknown`; downgrade back to the snapshot loads the same rows |

Drivers: `bench.sh` uses the continuous worker in separate PHP processes
(`fixtures/php/worker.php`: NOW `Queue::run()`, Fluent `Handler::handle()`),
each invocation capped with `php -d max_execution_time=<DELIVERY_BUDGET_S>`
(default 60s) on both sites, with per-cell `DELIVERY_TRANSPORT_DELAY_MS` and
`DELIVERY_FLUENT_EFFECTIVE_RATE=$RATE` exported and refreshed into the web
container (`refresh_web`). `counts.sh` is loopback-wake-only: it fires
`Queue::schedule(0)` once per cell and then only polls the DB — no cron
driving, no host ports. Both measure the same capture stream.

## Layout

```
docker-compose.yml          3 sites + db + cli profiles, internal network
fixtures/mu-plugins/        capture transport (before/after-capture delays) + egress block; env fluent rate pin (mounted in web AND cli containers)
fixtures/php/               seed-now / seed-fluent / worker / report (run in containers)
fixtures/sql/init.sql       creates the three databases
scripts/                    prepare up down reset-site counts bench interruption replay upgrade-downgrade hostjson.py
.work/                      generated (core copies, old snapshot, captures) — gitignored
results/                    measured JSON evidence — gitignored except summaries you keep
```

No script in this directory was executed while authoring it; run the smoke
block first on any new machine and check `results/` before trusting a cell.
