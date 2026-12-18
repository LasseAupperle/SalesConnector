# 09 · The nightly push stays at 04:00, and a crash says why (spec v1.0.0)

> Template version: spec-system 1.1.0. Status: **v1.0.0, released as plugin v1.3.1 on
> 2026-12-18** (§8). v0.2.0: one review (no
> blockers, 5 gaps, 8 minor; checked and applied, `DECISIONS.md` "specs/09: review"). Two small fixes Lasse asked for on
> 2026-12-18, both found around the v1.3.0 release (`DECISIONS.md` 2026-12-18, `specs/08` §8). One build phase,
> **F2**, then release **v1.3.1** (a patch: no contract change, no counting change, no Launch Hub change).
>
> **Not to be confused with** `specs/07` (v1.3.0, released) or `specs/08` phase F1 (the refund fix, released).

---

## 1. The two problems

**A. The nightly push moves.** `ensureScheduled()` plans `lusc_daily_push` as a *recurring* action with an interval
of 24 hours. Action Scheduler (4.1.0, in WooCommerce 11.3.2) plans the next one from the moment the last one
**ran** (`ActionScheduler_ActionFactory::repeat()` passes "now"), and it runs only when the site gets a visit. Every
delay adds up: on the live shop the 04:00 push had moved to 20:20. The settings screen promises 04:00.

**B. A crash leaves no reason.** An error thrown while the push is being built (the refund bug of `specs/08` was
one) escapes `pushRange()` before `recordAttempt()`. No row in the log, no retry, no admin notice; after a few
nights Action Scheduler stops planning the job.

## 2. Out of scope / do NOT do

- Do NOT change what a push contains, the window, the retry delays, the history chunks or the log's size.
- Do NOT put an error's own message in the log, in any place. It can hold data from the shop (a name, an
  address), and CLAUDE.md forbids customer data in logs. Class, file name and line only.
- Do NOT catch a PHP fatal that cannot be caught (memory, time limit). Action Scheduler marks those itself.
- Do NOT aim for 04:00 to the minute: the job still waits for the first visit after 04:00. It only no longer
  remembers yesterday's delay.

## 3. Behaviour

### 3.1 Planning (problem A)

The daily push becomes a *cron* action, which Action Scheduler plans from the clock and not from the last run.

```php
// Scheduler
public static function dailyCron( \DateTimeImmutable $firstRun ): string; // "0 3 * * *" for 04:00 in winter (Amsterdam)
```

Action Scheduler reads a cron expression in **UTC**, so `dailyCron()` gives the minute and hour of `nextFourAm()` in
UTC. `ensureScheduled()`, in this order:

1. Action Scheduler not loaded → nothing.
2. The push is running now (`as_next_scheduled_action()` is `true`) → nothing.
3. Nothing planned → plan it: `as_schedule_cron_action( nextFourAm, dailyCron, HOOK_DAILY, array(), GROUP, true )`
   (`true` = unique: two admin requests at the same moment cannot plan it twice).
4. Planned and already due → nothing: let it run first.
5. Planned exactly at `nextFourAm()` → nothing.
6. Planned in the future at another time → cancel `HOOK_DAILY` only, plan as in 3. If the cancelled run was
   **earlier** than the new one, also enqueue one "Push now", so no shop waits longer than a day for a push.

Step 6 is what repairs the shops that have drifted, and what follows summer and winter time (the UTC hour changes
twice a year). In autumn that means one extra push a year; accepted. After a clock change the old UTC hour can be used
once more before the check repairs it; accepted.

`ensureScheduled()` runs on activation and `admin_init`, as today, and now also on
`action_scheduler_ensure_recurring_actions`, the hook Action Scheduler fires once a day for exactly this. A shop
that nobody logs in to corrects itself too.

### 3.2 A crash is a failed push (problem B)

In `pushRange()`, everything from reading the orders up to and including the request is inside
`try { ... } catch ( \Throwable $error )`. On an error the attempt is recorded like any failed push:
`ok` false, no HTTP code, 0 periods, the same window, no notes, and the message of §3.3. `pushRange()` returns false. So:

- nightly and "Push now": the retry ladder runs (+5 min, +30 min, +2 h), and three failures in a row bring the
  existing admin notice. The nightly job itself ends normally, so Action Scheduler keeps planning it;
- "Push history": a chunk that crashes in `pushRange()` gets its row, and the chain goes on, as it does after a
  network error. A crash in the lookup of the oldest order, before there is a window to record, is not covered.

`recordAttempt()` itself stays outside the `try`: an error there is not a crashed push.

### 3.3 Copy (approved by Lasse 2026-12-18, OPEN-1 closed)

| English (source) | Dutch (nl_NL) |
|---|---|
| The push crashed (%s). Send this line to Launch Up. | De push is gecrasht (%s). Stuur deze regel naar Launch Up. |

`%s` is `<class> in <file name>:<line>`, for example `TypeError in OrderSource.php:71`: the class of the error,
`basename()` of its file, its line. Never its message or a full path: of an anonymous class only the part before
the NUL byte is used, because PHP puts the path behind it. A class in a namespace keeps its full name.

## 4. Files

| Path | What |
|---|---|
| `plugin/includes/Scheduler.php` | §3.1, §3.2 |
| `plugin/languages/launchup-sales-connector-nl_NL.po` + `.mo` | §3.3 |
| `plugin/tests/bootstrap.php` | new stub `as_schedule_cron_action`; `as_unschedule_all_actions` respects a given hook (today it ignores it; no existing test passes one); `lusc_test_reset_actions()` also empties `lusc_test_products` |
| `plugin/tests/Unit/Schedule/SchedulerTest.php` | new tests S1-S5, S7, S10, S11; **one named edit** (ledger entry 2026-12-18): `test_ensure_scheduled_registers_daily_at_next_four_am_once` expects type `cron` and the pattern instead of type `recurring` and the interval. It encodes the mechanism this spec replaces |
| `plugin/tests/cli/phasef2-check.php`, `.github/workflows/ci.yml` | new check, step "Gate F2" directly after "Gate F1" |
| `plugin/specs/02-push-scheduler-backfill.md` §2, `plugin/specs/08-order-source-refunds.md` §8, `plugin/CLAUDE.md`, this file, `DECISIONS.md` | docs |
| `plugin/launchup-sales-connector.php`, `plugin/readme.txt`, `README.md` | release v1.3.1 only (with the files of §3.3 if OPEN-1 changes the text) |

## 5. Cases and tests

| # | Case | Expected | Test |
|---|---|---|---|
| S1 | `dailyCron()` in summer and winter | `0 2 * * *` and `0 3 * * *`; a shop at +05:30 gives `30 22 * * *` | unit |
| S2 | Planned later today at 20:20, now 10:00 | replaced by 04:00 tomorrow, and one "Push now" is enqueued (the cancelled run was earlier) | unit |
| S3 | Planned tomorrow 20:20, now 21:00 | replaced by 04:00 tomorrow, no extra push | unit |
| S4 | Already due at 20:20, now 20:25; or at 04:00 in the future | nothing changes | unit |
| S5 | A retry is planned while the push is moved | the retry stays | unit |
| S6 | The real Action Scheduler runs an **overdue** daily push (an action that runs early keeps its planned time, so an early run would pass with the old code too). The check first shows the old interval drifting | the **next** one is planned at 04:00 shop time, not 24 hours after the run; the same after a drifted recurring action is repaired through `action_scheduler_ensure_recurring_actions` | wp-env |
| S7 | An error with personal data in its message is thrown while the push is built | one failed row, kind and window right, message names class, file and line; nothing of the error's message in the whole stored status; first retry at +5 min; an anonymous error class brings no path; an error during the request itself is caught too (added after the audit). The error comes from a product double in `$GLOBALS['lusc_test_products']` | unit |
| S8 | The same in WordPress, through the real Action Scheduler (`process_action`) | the action ends as `complete`; the row is there; a retry is planned; after the error is gone the next push is `ok` and the failures count is 0 | wp-env |
| S9 | The Dutch text | the compiled `.mo` returns it | wp-env |
| S10 | The clock changes (2027-03-28 and 2027-10-31) | moved to 04:00 of that day with the new UTC hour; one extra push in autumn, none in spring | unit |
| S11 | A history chunk crashes | one failed `backfill` row with its window; the next chunk is planned | unit |

## 6. Phase F2 - Fixed push time and crash reason

**Model:** Opus (the scheduler decides whether sales arrive at all). **Depends on:** base `442027f` (the move to WooCommerce
11.4.1, its own commit, CI green first: that version has a newer Action Scheduler). **Gate class:**
`auto`.

**Red first:** S2 and S7 shown failing before the change.

**Local gate** (from `plugin/`, full output shown; `$PHP` and `$COMPOSER` as in specs/07 §4):

```bash
"$PHP" "$COMPOSER" test && "$PHP" "$COMPOSER" lint; echo "GATE EXIT $?"
"$PHP" "$COMPOSER" test -- --testdox --filter SchedulerTest   # names S1-S5, S7, S10, S11
```

**CI gate:** the run of the phase's last commit on `main` is green and its log shows `PHASE4 OK`, `PHASEF1 OK`,
`S6 ok`, `S8 ok`, `S9 ok` and `PHASEF2 OK`.

`phasef2-check.php` runs on the real clock, uses the mock of `phase4-check.php`, and leaves the options and the
schedule as it found them, as `phasef1-check.php` does. It makes the crash with a filter on
`woocommerce_order_query_args` that throws.

```
S2 and S7 are printed failing before the change; the local gate prints GATE EXIT 0 with its full output; the CI run
of the last F2 commit is green with the lines above; no existing test is deleted, skipped or loosened except the one
named edit of §4; git diff --stat 442027f..<last F2 commit> lists only §4 files. Stop after 25 turns and report what
is blocking.
```

**Audit (Opus, `spec-conformance`)** before the release.

**Release v1.3.1** (gate class `manual`): bump and changelog, CI green, **Lasse's go** (with OPEN-1), tag, check the zip.
On Esoo: update and open wp-admin once. WooCommerce › Status › Scheduled Actions (Pending) then shows `lusc_daily_push`
in UTC: `03:00:00 +0000` with `0 3 * * *` in winter **is** 04:00. One extra `manual` row in the log right after the
update is the make-up push of step 6. No "Push history" needed.

## 7. Open items

- **OPEN-1 (closed 2026-12-18):** Lasse approved the text of §3.3 as written.

## 8. As built

**F2 closed 2026-12-18.** Commit `03107c4`; CI run 50300065628 green on WordPress 7.2 + WooCommerce 11.4.1 (S6, S8, S9 and
`PHASEF2 OK` in its log); S2 and S7 shown failing first. Opus audit: no blocker; its one test gap (an error during the
request itself) is closed with one more S7 test, shown failing on a version with the request outside the `try`.

**Released as v1.3.1 on 2026-12-18** with Lasse's go: tag on `7133804` (CI run 50300945264 green), release run
50302721393 green, the published zip compared with the tagged source and equal. The check on the Esoo shop (a `daily`
row shortly after 04:00) was still open when this was written.
