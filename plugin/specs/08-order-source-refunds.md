# 08 · Refunds are never read as orders (bug fix) spec v0.3.0

> Template version: spec-system 1.1.0. Status: **v0.3.0, 2026-12-16 (Opus)**: the F1 audit corrected
> the release advice (§7: "Push history" once on every shop); the code is unchanged. v0.2.0: one review (1 blocker in the
> release advice, 4 gaps, 4 minor; all verified and applied, DECISIONS 2026-12-16 "specs/08: review"). Written from the finding in
> `DECISIONS.md` 2026-12-16 "P11: OrderSource hands a refund to mapOrder when a refund is created inside the
> window". One phase: **F1**. Ships inside plugin **v1.3.0**; the release itself stays `specs/07` phase P12,
> which may not start before F1 is done (Lasse, 2026-12-16: "fix before releasing").
>
> **Not to be confused with** `specs/07` P11 (categories, done) and P12 (the release), or any Launch Hub
> spec. No contract change, no Launch Hub change.

---

## 0. Reading order

| File | Why |
|---|---|
| `plugin/CLAUDE.md`, `DECISIONS.md` (the 2026-12-16 entries) | ground rules, the finding |
| `plugin/specs/00-architecture.md` §4 | the counting definitions: this fix obeys them, it does not change them |
| `plugin/specs/02-push-scheduler-backfill.md` §1, §2 | the two queries that get the type |
| `plugin/includes/OrderSource.php`, `plugin/includes/Scheduler.php` (`oldestCountedMonth`) | the code |
| `plugin/tests/cli/phase4-check.php`, `seed-fixture.php` | the patterns the new check copies |

## 1. The bug

`OrderSource::ordersForWindow()` calls `wc_get_orders()` without a `type`. WooCommerce then uses
`wc_get_order_types( 'view-orders' )`, and refunds (`shop_order_refund`) are in that list
(`exclude_from_order_views => false`; read in WooCommerce 11.3.2). A refund has its own creation date and the
status `completed`, so a refund **created** inside the window comes back as if it were an order.
`mapOrder( \WC_Order $order )` then throws a `TypeError` (CI run 49915291577).

What that means for a shop:

- **The whole push fails**, not just the refund: nothing is sent for any month in the window. One refund
  blocks the nightly push and "Push now" until it falls out of the window, two to three months later. A
  "Push history" chunk fails the same way on a refund dated in its months, and the chain stops there.
- **The settings screen does not say why.** The error is thrown before `StatusStore::recordAttempt()`: no
  failure row, no reason, no retry and no admin notice. After 26 hours the status dot turns orange ("Last
  attempt failed or data is stale"). "Push now" answers "Started" and nothing appears in the log. The error
  itself is only under WooCommerce › Status › Scheduled Actions.
- **"Last success" is not proof of health.** "Test connection" and a successful "Push history" chunk set it
  too, so a shop whose nightly push crashes can show a recent date.
- Action Scheduler stops rescheduling a recurring action that keeps failing. The plugin's own check on
  `admin_init` plans it again the next time somebody opens wp-admin.

**The second query with the same gap.** `Scheduler::oldestCountedMonth()` (the start of "Push history") also
has no `type`. The lookup itself does not crash, but a refund can be the oldest result: a fully refunded order has the
status `refunded` and does not count, while its refund has the status `completed`. "Push history" then
starts at the refund's month, and its first chunk crashes on that same refund. With only the first query fixed
it would start too early.

## 2. Out of scope / do NOT do

- Do NOT change a counting definition (specs/00 §4). Refunds keep coming from `$order->get_refunds()` and
  keep being subtracted in the month of the **original order** (§4.4).
- Do NOT skip unexpected objects silently (no `instanceof` guard that continues): it would hide a wrong
  query behind numbers that are too low. The query is right, or the push fails.
- Do NOT touch `PeriodAggregator`, the DTOs, `PayloadBuilder`, `PushClient`, `CatalogueSource`, the retry
  ladder or the window.
- Do NOT make a crash visible in the status log here. That gap is real (§1) but it is a separate change with
  its own copy; see §8.
- Do NOT bump the version: that is P12 step 1.

## 3. The fix

### 3.1 One definition of "a counted order", used by both queries

```php
// OrderSource
/**
 * The wc_get_orders() arguments that select counted orders (specs/00 §4.1, specs/08).
 *
 * @return array<string, mixed>
 */
public static function countedOrderQuery(): array {
	return array(
		'type'   => 'shop_order',
		'status' => array( 'completed', 'processing' ),
	);
}
```

- `ordersForWindow()` and `Scheduler::oldestCountedMonth()` both build their arguments as
  `OrderSource::countedOrderQuery() + array( ... )`, with only their own keys (date, limit, paging, order)
  in the second array. Neither repeats `status` or `type`.
- A comment at `countedOrderQuery()` says why `type` is there: without it WooCommerce also returns refunds.
- `mapOrder( \WC_Order $order )` keeps its type.

### 3.2 Files

| Path | What |
|---|---|
| `plugin/includes/OrderSource.php` | `countedOrderQuery()`; used in `ordersForWindow()` |
| `plugin/includes/Scheduler.php` | `oldestCountedMonth()` uses it |
| `plugin/tests/bootstrap.php` | additive: the `wc_get_orders` stub also records its arguments in `$GLOBALS['lusc_test_order_queries']`, emptied by `lusc_test_reset_actions()`; what it returns does not change |
| `plugin/tests/Unit/Schedule/SchedulerTest.php` | one new test (R1); existing tests unchanged |
| `plugin/tests/cli/phasef1-check.php` | new wp-env check (R2-R6) |
| `plugin/tests/cli/phase11-check.php` | the comment above E8i's pinned clock only: the defect it names is fixed by this spec. The clock stays pinned; R5 covers the real clock |
| `.github/workflows/ci.yml` | one step "Gate F1", directly after "Gate 4" |
| `plugin/specs/02-push-scheduler-backfill.md` §1, §2 | both queries name the type, "Amended by specs/08" |
| `plugin/specs/07-product-categories.md` | v0.4.1: P12 depends on F1; step 1 changelog names the fix; step 4 gets the diagnosis and the repair of §7 |
| `plugin/CLAUDE.md` | index row for this spec |
| `plugin/specs/08-order-source-refunds.md` | this spec; §9 at close |
| `DECISIONS.md` | entries |

## 4. Behaviour

| # | Case | Expected | Test |
|---|---|---|---|
| R1 | Every order query the plugin makes | asks for `type` `shop_order` and the two counted statuses: a backfill chunk makes both queries (oldest month and window), and both are checked | `SchedulerTest::test_r1_*` |
| R2 | The fixture reaches the bug | the old query (same arguments, no `type`) returns the refunds of **A, B and C** by parent order (the seed has refunds of its own, so "at least one" would prove nothing) | `phasef1-check` |
| R3 | Partial refund created in the window, order in the window | the order is returned once, with one refund line; no extra order appears | `phasef1-check` |
| R4 | Refund created in the window, order **older** than the window | neither the order nor the refund is returned (the older month is corrected by "Push history", as today) | `phasef1-check` |
| R5 | Real push on the **real clock** with R3, R4 and a fully refunded order present | one request; the product's row for the order's month is quantity 2 and revenue 40.00 (3 × 20.00 minus one); `orders` for that month rises by exactly 1; no period for R4's month; `last_result` is `ok` | `phasef1-check` |
| R6 | "Push history" when the oldest `completed` record is a refund of a fully refunded order | the chain starts at the oldest counted **order** (`2026-01`), not at the refund's month (`2025-06`) | `phasef1-check` |

## 5. Phased build sequence

### Phase F1 - Refunds are never read as orders

**Model:** Opus (it decides which records become revenue). **Depends on:** base `29c1ecd`. **Gate class:**
`auto`.

**Red first.** R1 is run and shown failing before the fix. For the wp-env rows the red evidence is CI run
49915291577 (the crash on the real clock), and R2 and R6 assert inside the check that the old query still
returns the refund.

**`phasef1-check.php`.** Runs after Gate 4 (the seeds exist, no later gate counts orders). Same style as
`phase4-check.php`: `pre_http_request` mock, `lusc_settings` with a test key, one line per row
(`R2 ok` ... `R6 ok`), then `PHASEF1 OK`. No mail: the `pre_wp_mail` filter of `seed-fixture.php`. Every refund it makes is checked
for a `WP_Error`. It makes its own two products (20.00 each) and orders:

- **A**: created 10 minutes ago, completed, 3 pieces; a refund of 1 piece (20.00, with its line item) dated
  5 minutes ago. Month boundaries: every expectation uses A's own month in shop time, never "this month".
- **B**: created 5 months ago, completed, 1 piece on a second product of its own; an amount-only refund of
  5.00 dated 5 minutes ago.
- **C**: created 10 minutes ago, completed, 1 piece on B's product; fully refunded 5 minutes ago. Precondition: its status
  is now `refunded`.
- **D** (made for R6, after R5): created 2025-06-05, fully refunded on 2025-06-10. Precondition: status
  `refunded`, and the old oldest-order query returns a `shop_order_refund` dated 2025-06.

R5 counts the counted orders of A's month (`type` `shop_order`) **before** making A, so `orders` is compared
with a measured number. It calls `( new Scheduler() )->handlePushNow()` with no injected clock and reads the
captured body. R6 uses the pinned clock of phase 4 (2026-07-15 10:00) and `handleBackfillChunk( 0, 6 )`: the
logged window must be `2026-01…2026-04`.

Cleanup: delete its orders, refunds, products and scheduled actions, and put `lusc_settings` and `lusc_status`
back as they were found (the uninstall gate tests something only while `lusc_status` exists);
then `ensureScheduled()` on the real clock, as phase 4 does.

**Local gate** (from `plugin/`, full output shown; `$PHP` and `$COMPOSER` as in specs/07 §4):

```bash
"$PHP" "$COMPOSER" test && "$PHP" "$COMPOSER" lint; echo "GATE EXIT $?"
```

**CI gate.** The run of the phase's last commit on `main` is green, and these lines are printed from its log:

```bash
gh run view <id> --log | grep -E 'PHASE(0|2|3|4|5|9|11|F1) OK|R[2-6] ok'
```

**Gate condition.**

```
R1 is printed failing before the change; the local gate prints GATE EXIT 0 with its full output; the CI run
of the last commit is green and its log shows PHASE2, PHASE4, PHASE11 and PHASEF1 OK and the lines R2 ok to
R6 ok; no existing test or fixture is deleted, skipped or loosened (phase11-check.php changes in a comment
only); git diff --stat 29c1ecd..<last F1 commit> lists only §3.2 files. Stop after 25 turns and report what
is blocking.
```

**Conformance audit (Opus, `spec-conformance`)** on the diff against this spec, before P12 starts.

## 6. Errors

None new. A wrong record type still fails loudly.

## 7. Release and Lasse's check (runs in specs/07 P12)

- The changelog of 1.3.0 names the fix.
- **Every shop, after the update: press "Push history" once.** No diagnosis decides this. A shop can have been
  hit and look healthy again: a refund on 20 September stops every push until 30 November; on 1 December the
  window starts at 1 October, the nightly push works again, and September stays as it was on 20 September. The
  log keeps ten rows, so it no longer shows the gap. Launch Hub overwrites a month it already has, so a repeat
  does no harm.
- **What it sends:** every month that has a counted order, oldest first in chunks of six months, then a "Push
  now" of its own. If all counted orders are in this month and the two before, there is nothing to send and no
  row appears; press "Push now" instead. A month whose orders were all fully refunded since is not sent, so
  Launch Hub keeps its old figure (existing behaviour, not changed here).
- **Check the result:** every `backfill` row and the closing `manual` row show HTTP 200. A failed chunk is not
  retried and the chain goes on without it: if one failed, press "Push history" again.
- **For information only:** a `daily` row with HTTP 200 from last night says the push works today, not that the
  months before are right. A failed `lusc_daily_push` under WooCommerce › Status › Scheduled Actions says the
  shop was hit recently.

## 8. Open items

- **Follow-up, not in F1:** a push that crashes leaves no trace in the status log and no admin notice (§1).
  Proposed as its own small spec after v1.3.0. Lasse decides. **Closed 2026-12-18: `specs/09`.**

## 9. As built

**F1 closed 2026-12-16.** Commit `b8c4703`; CI run 49923478666 green on WordPress 7.2 + WooCommerce 11.3.2 (R2 to
R6 and `PHASEF1 OK` in its log); local gate 101 tests and lint, exit 0; R1 shown failing first. Opus audit: no gap
in code, tests or scope; its points on §7 are in v0.3.0. Released with v1.3.0 (specs/07 P12).
