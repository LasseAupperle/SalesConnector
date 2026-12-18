# Decisions ledger

Append-only record of decisions taken when a spec was silent, ambiguous, self-contradictory, or
contradicted by reality. **Never edit or delete an entry** — supersede it with a new one that
references the old by date.

Each entry:

```
## YYYY-MM-DD · <short title>
- **Type:** contradiction | ambiguity | gap
- **Trigger:** what forced a decision (the spec text, the ambiguity, or the reality that broke it)
- **Decision:** what we chose to do
- **Rationale:** why
- **Touches:** files/specs affected
```

Trigger types:

- **contradiction** — the spec, a doc, or a prior decision disagrees with reality or with itself.
- **ambiguity** — the spec permits more than one reasonable reading and one had to be picked.
- **gap** — the spec is silent on something a build had to decide.

---

## 2026-09-11 · The declared baseline had fallen behind what a shop actually installs

- **Type:** contradiction
- **Trigger:** `CLAUDE.md` pins the baseline at WordPress **6.9+**, WooCommerce **10.x**, and
  specs/02 §5, specs/04 §3 and specs/05 phase 0 repeat it in the plugin headers, `readme.txt` and
  `.wp-env.json`. Reality moved past it: WooCommerce **11.1.0** is stable, requires WordPress
  **7.0**, and is tested to **7.1** — which is the current WordPress release. A creator shop set up
  today therefore runs a combination the plugin neither declares nor tests, and the CI wp-env job
  only stayed green because WooCommerce was pinned back to 10.9.4 on 2026-09-11 to stop it failing
  to activate at all.
- **Decision:** move the baseline to WordPress **7.0+** (tested 7.1), WooCommerce **11.0+** (tested
  11.1), PHP **8.1+** unchanged. Pin `.wp-env.json` and the gate-6 workflow to WordPress 7.1 and
  WooCommerce 11.1.0 — both sides pinned, as the 2026-09-11 breakage taught — and run every CLI
  gate against that pair before releasing.
- **Rationale:** the floor is set by WooCommerce, not by us: the plugin uses no 7.x API, so 7.0 is
  simply the lowest WordPress that can run the WooCommerce we now require. Declaring less than we
  test is a promise we cannot keep; declaring more than a shop can install is a shop that cannot
  activate the plugin. Lasse asked for the newest versions to be the ones that are working and
  tested, which makes the pinned pair the release gate rather than a convenience.
- **Touches:** `plugin/CLAUDE.md`, `plugin/launchup-sales-connector.php`, `plugin/readme.txt`,
  `.wp-env.json`, `.github/workflows/ci.yml`, `.github/workflows/gate6.yml`, `README.md`,
  `plugin/specs/02-push-scheduler-backfill.md`, `plugin/specs/04-updates-distribution.md`,
  `plugin/specs/05-build-phases-gates.md`

## 2026-09-11 · The action buttons never said what they do

- **Type:** gap
- **Trigger:** specs/03 §2 lists three actions — Test verbinding, Push nu, Historie pushen — and
  specifies what each one DOES, but says nothing about explaining them on screen. Only "Historie
  pushen" happens to carry a `<p class="description">`; "Push nu" carries none. Lasse, connecting
  the first shop, asked what the difference between the two is, from the screen itself: the buttons
  are named after their implementation (a push, a backfill) rather than after the moment somebody
  needs them.
- **Decision:** give every action its own one-line description under the Actions card, in the same
  place the existing one lives, and say what a push CARRIES — the catalogue rides along on every
  push, which is the part that makes products appear in Launch Hub and is invisible from the button
  label. Spec updated to require it, so a fourth action cannot arrive unexplained.
- **Rationale:** the person using this screen sets up a shop a few times a year and is not a
  developer. "Push now" and "Push history" are distinguishable only if you already know there is a
  rolling window — which is written in specs/02 and nowhere the operator will ever look. A label
  that needs the spec to be understood is an unfinished label.
- **Touches:** `plugin/specs/03-settings-admin-ui.md`, `plugin/includes/SettingsPage.php`,
  `plugin/languages/launchup-sales-connector-nl_NL.po` (+ compiled `.mo`)

## 2026-12-06 · specs/07: Lasse's answers

- **Type:** gap
- **Trigger:** Launch Hub's specs/33 (Analyse page, contract 1.3) left the plugin side to a separate spec
  (its OPEN-2) and named one known limit: the catalogue carries published products only (specs/06 §2), so a
  product that sold and was later unpublished never gets categories, and its sales read "Geen groep" in
  Analyse unless somebody pins a group by hand. Three questions went to Lasse on 2026-12-06.
- **Decision:**
  1. **Unpublished products that sold: option B.** Every product that sold in the months a push carries
     and is not in the published list is added to the catalogue with its real WooCommerce status and its
     categories. Launch Hub then marks it as no longer for sale (hidden from its default pricing list, no
     longer counted as unpriced); Lasse accepted that side effect. Rejected: A (keep the limit) and C (a
     categories-only list, which would have needed a Hub contract change).
  2. **Build order: Launch Hub first.** The Hub's specs/33 phases and its release v1.18.0 come before
     plugin phase P11; the plugin's P13 checks against the live Hub.
  3. **No back-fill instruction.** The release does not ask anybody to press "Push history"; only the
     rolling window (this month and the two before) brings sold products' categories.
- **Rationale:** Lasse's calls; B uses the status signal the Hub was built to read (specs/06 §2: only an
  explicit non-publish status deactivates a product), and the product's name already leaves the shop on
  the order lines of the same months.
- **Touches:** `plugin/specs/07-product-categories.md` (§1, §2, §3.4, §6), launch-hub `specs/33` §3.5

## 2026-12-06 · specs/07: the writer's calls

- **Type:** gap
- **Trigger:** what specs/07 v0.1.0 decides that neither Lasse's answers nor the Hub's specs/33 §3.5 settle.
- **Decision:**
  1. Every catalogue entry always carries `categories` (an array, `[]` when none, never null): the Hub
     replaces a product's links with what it receives, so an absent key would keep stale links.
  2. Term names are decoded with `htmlspecialchars_decode( ..., ENT_QUOTES )`, because WordPress stores
     `&`, `<`, `>`, `"` and `'` as entities in term names; the wp-env gate proves the round trip.
  3. The plugin pre-checks every Hub limit, so a category never costs a whole push (`LU-SAL-004`): names
     1 to 200 code points and at most 300 UTF-16 code units, else skipped with a local note; at most 50
     categories per product, the lowest term ids kept, with a note.
  4. Sold products outside the published list are ordered newest month first; the published list comes
     first in the 500 cap, so 1.2's behaviour is unchanged for every shop under 500 published products.
  5. The plugin version moves to 1.3.0 only in P13 (one version per delivery); P11 and P12 are pushed to
     `main` without a release, which no shop installs.
  6. Phase labels: P11 Sonnet (public shop data into an existing list), P12 Opus (moves specs/06 §2's
     privacy line), P13 Opus (production).
  7. The spec names no Launch Hub internals (tables, functions, production details): this repo is public.
- **Rationale:** each keeps a push from failing over metadata, keeps payloads deterministic, or keeps the
  existing behaviour where nobody asked for a change.
- **Touches:** `plugin/specs/07-product-categories.md`

## 2026-12-06 · specs/07: review pass 1

- **Type:** contradiction
- **Trigger:** the first review of specs/07 v0.1.0 (fresh Opus reviewer): 2 blockers, 5 gaps, 3
  contradictions, 9 gate points, 10 minor. Each was checked against the code or the WooCommerce source
  before it was applied.
- **Decision:** applied in v0.2.0:
  1. Blocker: WooCommerce treats an empty `include` as no filter, so a sold read on an empty id list would
     send every unpublished product. The sold read now runs only on a non-empty list (checked per batch);
     E16a tests it on the real path.
  2. Blocker: `priceOf()` sends `0.0` when a variable product has no visible variations (`(float) false`),
     which overwrites the Hub's list price; every trashed variable product hits it. `priceOf()` now
     returns null unless the raw price is numeric (P11); E13 and E17 test it.
  3. The Hub's cap of 500 distinct categories per push is pre-applied in `CatalogueMerge` (same rule as
     the Hub, no warning). Sold entries keep the given order (`'orderby' => 'include'`).
  4. Privacy: the claim "a product that sold is not an unannounced design" was wrong: staff can buy a
     draft or private product, so a test order makes it "sold". §3.8 now states the real delta, and it goes
     to Lasse as OPEN-2 before P12.
  5. Correction to "the writer's calls" item 2: WordPress stores `&`, `<`, `>` as entities in a term name;
     quotes stay as typed. The decode is unchanged (it is a superset); the spec text is corrected.
  6. specs/06 §2 and §4 get an "Amended by specs/07" note in P12; `tests/bootstrap.php` may gain stubs
     (additive only); the CI pin move has its own conditional scope row.
  7. Gates: unit rows are proven by testdox method names (`test_e<n>_...`), wp-env rows by one printed line
     per row; fix commits are allowed and the gate is the CI run of the phase's last commit; the P12 check
     drives the real push handler and captures the sent body; a product with no category is made with
     `wp_set_object_terms( ..., array() )` because WooCommerce assigns the default category on save.
  8. Notes are one per category (not per product) and one cap note per push; the local PHP path is out of
     the public spec.
- **Rationale:** the reviewer's evidence held on every point checked; the two blockers would have caused
  a privacy leak and wrong Hub data.
- **Touches:** `plugin/specs/07-product-categories.md` v0.2.0

## 2026-12-07 · specs/07: option A replaces option B

- **Type:** contradiction
- **Trigger:** on 2026-12-07 Lasse answered an older interview question (from 2026-11-10) with option A
  ("published only, pin old products by hand"), which contradicts his 2026-12-06 choice of option B in
  "specs/07: Lasse's answers". Asked which stands, he explained what he meant on 2026-12-06: a product that
  sold and is then set to draft or private must not lose its category in Launch Hub. Old products that
  never reached Launch Hub may be pinned by hand.
- **What was established:** Launch Hub's specs/33 §3.5 already says "a product missing from the push keeps
  its links". A product pushed once while published keeps its categories after it is unpublished, under
  option A too. B only adds products that were never pushed while published (all old ones, and one
  published and unpublished between two pushes), at the cost of a phase and a privacy delta (a staff test
  order on an unannounced design would send its categories, price and status).
- **Decision:** Lasse, 2026-12-07: option A. specs/07 v0.3.0:
  1. The catalogue holds published products only, as in specs/06 §2; every entry carries `categories`.
  2. The old P12 (sold products outside the published list) is removed with `SoldProducts`,
     `CatalogueMerge`, the `Scheduler` change, `phase12-check.php` and the specs/06 §2/§4 amendment. The
     release, P13 in v0.2.0, is now **P12**. Phase labels: P11 Sonnet, P12 Opus.
  3. Kept from v0.2.0: the `priceOf()` fix (a published variable product with no visible variation hits
     it too) and the 500 distinct categories per push cap, which moves into `CategoryList::capDistinct`
     (P11). The copy line (OPEN-1) moves to P11 and loses its sentence about unpublished products.
  4. Lasse, same day: the CI pins move to the newest stable pair in P11 (today WordPress 7.1.5 +
     WooCommerce 11.3.1), unconditionally, as he asked on 2026-09-11; the floors stay 7.0 / 11.0.
  5. These points of the 2026-12-06 entries no longer apply: "Lasse's answers" item 1 (option B) and item
     3 (no back-fill: moot, every push carries the whole catalogue); "the writer's calls" item 4 (sold
     order) and the P13 numbering of items 5 and 6; "review pass 1" items 1, 3 (the merge part), 4 and 6
     (the specs/06 §2/§4 note). Everything else in those entries stands.
- **Rationale:** A meets what Lasse needs with no extra phase, and nothing unpublished ever leaves the
  shop.
- **Touches:** `plugin/specs/07-product-categories.md` v0.3.0, `plugin/CLAUDE.md` (index row), launch-hub
  `specs/33` §3.5 (v0.3.3)

## 2026-12-07 · specs/07 OPEN-1: copy approved as written

- **Type:** gap
- **Trigger:** specs/07 v0.3.0 OPEN-1: the §3.6 line under the Actions card needed Lasse's approval
  before P11.
- **Decision:** Lasse, 2026-12-07: approved as written, English and Dutch.
- **Rationale:** screen text is the product owner's call.
- **Touches:** `plugin/specs/07-product-categories.md` §3.6, §6 P11, §11

## 2026-12-07 · specs/07: review of v0.3.0

- **Type:** contradiction
- **Trigger:** two fresh review passes over specs/07 v0.3.0, per Lasse's review split: a Sonnet fact pass
  (1 blocker, 3 gaps, 1 contradiction, 4 minor) and an Opus judgement pass (0 blockers, 6 gaps, 7 gate
  points, 7 minor). The blocker and the zod claim were re-checked live before applying (WooCommerce 11.3.1
  `WC_Post_Data::force_default_term`; zod 4.6.7 accepts 151 emoji under `max(300)`).
- **Decision:** applied in v0.4.0:
  1. Blocker: E8e's recipe could not work. WooCommerce re-adds the default category when
     `wp_set_object_terms()` empties `product_cat`. E8e now clears with
     `wp_delete_object_term_relationships()`, then `clean_post_cache()`, and asserts the precondition
     through `wc_get_product()->get_category_ids()` (product object caching is on by default since
     WooCommerce 11.0). This corrects item 7 of "specs/07: review pass 1" (2026-12-06), which named the
     same recipe.
  2. zod 4.6.7 counts code points, not UTF-16 units: the 300-unit rule and the emoji cases are removed; a
     name of at most 200 code points always passes. Hub specs/33 §3.5 now names `btrim` and `char_length`
     so both sides count the same way.
  3. `categories` must always be a PHP list (`array_is_list`): a list with gaps encodes as a JSON object
     and the Hub refuses the whole push. E3 and E11 test it; E8h and E8i check it in WordPress.
  4. Names are read raw (`get_term()->name`); `get_term_field()` would add curly quotes. E8b uses quotes too.
  5. Writer's call: decoding uses `html_entity_decode( ..., ENT_QUOTES | ENT_HTML5, 'UTF-8' )` instead of
     `htmlspecialchars_decode`, so an entity a person typed (`&eacute;`) arrives as the shop shows it
     (`é`); `&amp;amp;` still decodes once. A NUL byte inside a name is skipped (Postgres `jsonb` refuses
     it).
  6. Gates: the real push path (E8i) and the distinct cap in WordPress (E8j) are proven; the `.mo` line
     (E13) is proven; E8a cannot pass without sorting; E10 first proves its fixture reaches the bug; E4
     proves skipping comes before the cap; E8g uses a new instance; the CI grep prints the version lines
     (tested on run 38045956828); E9 leaves the testdox list; the base is `<P11 base>`, not the spec
     commit; no fifth test edit without Lasse's go; red first also covers `PushClientTest` on '1.3'.
  7. The pin move is P11's first commit alone; a red run reverts it and P11 continues on the old pins
     (the pin move becomes its own follow-up). Pin row: WordPress "Tested up to" stays 7.1, `ci.yml`
     comments follow, `gate6.yml` is edited but not run, specs/05 line 8 is history.
  8. Minor: specs/02 §3 (not §5) maps the LU-SAL codes; "any contract string up to 10 characters"; §0's
     specs/00 row; the privacy wording names hidden and password-protected products; Lasse's answer of
     2026-12-07 to the hierarchy question ("ticked ones, own name": only the categories ticked on the
     product, each under its own name) is recorded here, because §2 quotes it.
  Not applied: a tie-breaker in the catalogue query's order (touches specs/06's query; its own decision);
  shipping the pin move before Hub v1.18.0 (kept inside P11, first commit).
- **Rationale:** each point was a gate that could pass on nothing, a builder's solo call, or a push the
  Hub would refuse.
- **Touches:** `plugin/specs/07-product-categories.md` v0.4.0, launch-hub `specs/33` §3.5

## 2026-12-16 · P11: the CI pins lag the newest pair again (move to WordPress 7.2 + WooCommerce 11.3.2)

- **Type:** contradiction
- **Trigger:** specs/07 §4 says to check the newest stable pair again at the start of P11 and move both
  pins together. Checked 2026-12-16 on `api.wordpress.org/core/version-check/1.7` (newest stable
  **7.2**, tag `7.2` exists on `WordPress/WordPress`) and `api.wordpress.org/plugins/info/1.2`
  (WooCommerce **11.3.2**, last updated 2026-12-10, requires WordPress 7.0, tested to 7.1.5; the zip
  `woocommerce.11.3.2.zip` answers 200). The spec's own figures (7.1.5 + 11.3.1) were the newest on
  2026-12-07 and are no longer. The pins at the P11 base (f8e4d02) are WordPress 7.1 + WooCommerce 11.1.0.
- **Decision:** move both pins together, in P11's first commit alone: `.wp-env.json` core
  `WordPress/WordPress#7.2` and WooCommerce `woocommerce.11.3.2.zip`; `gate6.yml` the same (edited,
  not run); `ci.yml` job name and pin comment; `readme.txt` "Tested up to" 7.2 and "WC tested up to" 11.3;
  plugin header "WC tested up to" 11.3; `plugin/CLAUDE.md` baseline line; `README.md` row. The declared
  floors stay 7.0 / 11.0. "Tested up to" follows the WordPress pin (7.2), not the row's "stays 7.1",
  which assumed a 7.1.5 pin. The recorded pair for the P11 gate is therefore **7.2 + 11.3.2**. If the
  run is red on an existing gate step the pin commit is reverted (specs/07 §4) and a gap entry follows.
- **Rationale:** Lasse's standing rule (2026-09-11, repeated 2026-12-07) is that the tested pair is the
  newest pair. WooCommerce 11.3.2 declares tested-up-to 7.1.5, one patch line below 7.2; whether that
  matters is exactly what the CI run shows.
- **Touches:** `.wp-env.json`, `.github/workflows/ci.yml`, `.github/workflows/gate6.yml`,
  `plugin/readme.txt`, `plugin/launchup-sales-connector.php` (header comment only, no version bump),
  `plugin/CLAUDE.md`, `README.md`

## 2026-12-16 · P11: OrderSource hands a refund to mapOrder when a refund is created inside the window

- **Type:** contradiction
- **Trigger:** CI run 49915291577 (commit c2f3cdb, WordPress 7.2 + WooCommerce 11.3.2), step "Gate 11",
  row E8i, which runs the scheduler's push-now handler on the real clock: `E8a` to `E8h` printed ok, then
  `Fatal error: Uncaught TypeError: OrderSource::mapOrder(): Argument #1 ($order) must be of type
  WC_Order, Automattic\WooCommerce\Admin\Overrides\OrderRefund given, called in OrderSource.php on line 71`.
  Cause, read in the WooCommerce 11.3.2 source: `OrderSource::ordersForWindow()` calls `wc_get_orders()`
  with a status and date filter but no `type`; the default type is `wc_get_order_types( 'view-orders' )`
  and `shop_order_refund` is registered with `exclude_from_order_views => false` (includes/
  class-wc-post-types.php), so refunds are in that list. A refund has the status `completed` and the
  creation date of the refund itself, so a refund created inside the rolling window (this month and the
  two before) is returned as if it were an order. specs/02 §1 and specs/00 §4 read refunds only through
  `$order->get_refunds()`; this path contradicts them. Why no earlier gate saw it: phase 2 and phase 4
  pin their windows in the past (2026-04 to 2026-07), and the fixture's refunds are created at CI time,
  outside those windows.
- **Impact (not measured on a live shop):** on any shop where a refund was created in the last three
  months, the nightly push, "Push now" and each backfill chunk reaching that window would throw this
  TypeError in the Action Scheduler job. Live plugin v1.2.1 has the same code. Whether Esoo has such a
  refund today is not known to this session.
- **Decision:** (1) P11 does not touch `OrderSource` (specs/07 §1 lists it under "must not touch"; a fix
  decides what the engine counts, which specs/00 §4 reserves). (2) Row E8i keeps its real path (the
  push-now handler, the real `OrderSource`, `PayloadBuilder`, `PushClient`) but gets a pinned clock in the
  past, `new Scheduler( $clock )` as phase 4 does (2026-07-15 10:00, shop time), so the check proves
  contract 1.3 and the categories and does not depend on the refund defect. (3) The defect is reported to
  Lasse as a finding with the CI evidence; the fix (a `type => 'shop_order'` filter, or skipping non
  `WC_Order` results, plus a gate with a refund inside the window) is its own spec and phase, judged by
  Opus, and should be released before or with v1.3.0.
- **Rationale:** a categories phase must not silently widen into the order engine; a gate that passes
  only because it avoids a known defect must say so in the ledger, not in a comment.
- **Touches:** `plugin/tests/cli/phase11-check.php` (E8i only); finding for a follow-up spec.

## 2026-12-16 · P11: one more E11 case, from the Opus conformance audit

- **Type:** gap
- **Trigger:** the P11 audit (Opus `spec-conformance`) found that the E11 fixtures of specs/07 §7 can
  not tell the right `capDistinct` from two wrong ones: both capped fixtures meet their refs in
  alphabetical order and each removed ref occurs once, so "keep the lowest refs by key" and "`removed`
  counts distinct refs, not occurrences" both stay green. Checked against the fixtures: true.
- **Decision:** add one unit case to `CategoryListTest` (an addition, no existing test changed): cap 3,
  input `[d,c]`, `[a]`, `[b,d]`, `[b]`, expected `[d,c]`, `[a]`, `[d]`, `[]` and `removed` 2.
- **Rationale:** the case separates first-by-appearance from lowest-by-key and occurrences from
  distinct refs; the spec's §3.5 defines both.
- **Touches:** `plugin/tests/Unit/Engine/CategoryListTest.php`

## 2026-12-16 · specs/08: the refund fix goes into v1.3.0, and P12 is prepared while F1 runs

- **Type:** gap
- **Trigger:** the finding "P11: OrderSource hands a refund to mapOrder when a refund is created inside the
  window" (same date) needed its own spec and phase. specs/07 P12 says nothing about it, and the house rule
  is that a phase does not start before the previous gate is green.
- **Decision:**
  1. Lasse, 2026-12-16: spec the fix and fix it before releasing. `specs/08` phase **F1** is that fix, and
     specs/07 P12 (v0.4.1) depends on it.
  2. Lasse, same day: do F1 and P12 at the same time where waiting time allows. Read as: P12's files
     (version, changelog, docs) may be **prepared** while F1's gate and audit run. The bump is pushed only
     after F1's CI run is green, and the tag still waits for the audit and Lasse's go.
  3. Writer's call: the fix is the query (`type` `shop_order`), in one definition used by both order
     queries. No `instanceof` guard that skips other records: it would turn a wrong query into sales numbers
     that are silently too low.
  4. `Scheduler::oldestCountedMonth()` has the same gap and is fixed with it: a refund could decide where
     "Push history" starts.
  5. The counting definitions (specs/00 §4) do not change, so by the README's version rule this is not a
     major version; it travels in the minor 1.3.0.
- **Rationale:** one definition of a counted order means a third query cannot forget the type.
- **Touches:** `plugin/specs/08-order-source-refunds.md`, `plugin/specs/02-push-scheduler-backfill.md`,
  `plugin/specs/07-product-categories.md`, `plugin/includes/OrderSource.php`, `plugin/includes/Scheduler.php`,
  tests and CI as listed in specs/08 §3.2

## 2026-12-16 · specs/08: review of v0.1.0

- **Type:** contradiction
- **Trigger:** a fresh Opus review of specs/08 v0.1.0: 1 blocker, 4 gaps, 4 minor; no fault in the code fix.
  Each point was checked against the code before it was applied.
- **Decision:** applied in v0.2.0:
  1. Blocker: the release advice judged a shop by "last success" and repaired with "Push now" when that date
     was recent. "Test connection" sets that date too, and a month that left the window during the outage would
     keep old numbers silently. The check is now the `daily` row in the status log, and the repair is one
     "Push history". The changelog says the same.
  2. The impact text was wrong on one point: the status dot does turn orange after 26 hours; it gives no reason.
  3. Gate: R2 must find the refunds of the check's own orders (the seed's refunds would satisfy "at least
     one"); every refund creation is checked for an error; the check restores both options, because deleting
     `lusc_status` would leave the uninstall gate testing nothing; the spec file itself is in §3.2.
  4. Minor: the history chain crashes on its first chunk today; the mail filter is the seed's; a turn cap.
- **Rationale:** the advice would have declared a shop repaired while an older month stayed wrong.
- **Touches:** `plugin/specs/08-order-source-refunds.md` v0.2.0, `plugin/specs/07-product-categories.md`

## 2026-12-16 · specs/08: the audit of F1 corrects the release advice

- **Type:** contradiction
- **Trigger:** the F1 conformance audit (Opus) passed the code, the tests and the scope, and found that specs/08
  v0.2.0 §7 still judged a shop by last night's `daily` row. Checked against `Scheduler::rollingWindowStart()`:
  a refund on 2026-09-20 stops every push until 2026-11-30; from 2026-12-01 the window starts at 2026-10-01, so
  the push works again and September is never corrected. The ten-row log no longer shows it.
- **Decision:** v1.3.0 asks for "Push history" once on **every** shop, without a diagnosis. The check after it
  is every `backfill` row and the closing `manual` row on HTTP 200, because a failed chunk is not retried. Two
  sentences about what "Push history" sends are made exact. specs/07 §2 forbade asking for "Push history"; that
  line was about the categories and now says so. specs/08 v0.3.0; no code change.
- **Rationale:** repeating it is harmless (Launch Hub overwrites the month), missing it leaves wrong figures.
- **Touches:** `plugin/specs/08-order-source-refunds.md`, `plugin/specs/07-product-categories.md`,
  `plugin/readme.txt` (1.3.0 changelog)

## 2026-12-18 · v1.3.0 released; specs/07 closed as v1.0.0

- **Type:** gap
- **Trigger:** specs/07 P12 step 6 asks for a release record, and the live check showed one thing no spec covers.
- **Decision:**
  1. Released with Lasse's go: tag `v1.3.0` on 12f0fa0 (details in specs/07 §13). The Esoo shop is updated and
     its push and history rows are all HTTP 200; Lasse confirmed the categories in Launch Hub.
  2. **Found, not changed:** the nightly push does not stay at 04:00. On the live shop it runs in the evening
     and a little later each day. A recurring action is planned a day after the moment it really **ran**, and it
     runs only when the site gets a visit, so every delay adds up. specs/02 §2 expected at most an hour of drift
     around clock changes. It does no harm: the push still runs once a day and repeats three months.
  3. Open for Lasse, both as one possible small follow-up: keep the push near 04:00, and show the reason in the
     status log when a push crashes (specs/08 §8).
- **Rationale:** a release closes what was specified; new behaviour gets its own spec.
- **Touches:** `plugin/specs/07-product-categories.md`, `plugin/CLAUDE.md`, `README.md`

## 2026-12-18 · The CI pins move to WooCommerce 11.4.1

- **Type:** contradiction
- **Trigger:** WooCommerce 11.4.1 came out on 2026-12-17 (requires WordPress 7.1, tested to 7.2; checked on
  `api.wordpress.org`), two days after the pins moved to 11.3.2. It carries a newer Action Scheduler, and the next
  fix (specs/09) depends on how Action Scheduler plans the daily push.
- **Decision:** pin WooCommerce 11.4.1; WordPress stays at 7.2, which is still the newest. Both are tested together
  in this commit alone, before any specs/09 code. The declared floors stay 7.0 / 11.0: the plugin uses nothing
  newer. If the run is red on an existing gate, this commit is reverted and specs/09 goes on with 11.3.2.
- **Rationale:** the tested pair is the newest pair (Lasse, 2026-09-11 and 2026-12-07); shops get 11.4.1 as an
  ordinary update.
- **Touches:** `.wp-env.json`, `.github/workflows/ci.yml`, `.github/workflows/gate6.yml`, `plugin/readme.txt`,
  `plugin/launchup-sales-connector.php` (header line only), `plugin/CLAUDE.md`, `README.md`

## 2026-12-18 · specs/09: the push time and the crash reason

- **Type:** contradiction
- **Trigger:** Lasse asked for both follow-ups of "v1.3.0 released" (same date) to be built right away, in the same
  session. specs/02 §2 says the daily push is a recurring action with a fixed interval and calls the drift at most
  an hour; on a live shop it was sixteen hours.
- **Decision:**
  1. The daily push becomes a cron action (planned from the clock), no longer an interval (planned from the last
     run). Action Scheduler reads the expression in UTC, so the plugin re-plans it when the shop's clock changes.
  2. A push planned at another time is moved, also without anybody opening wp-admin, through Action Scheduler's
     own daily hook `action_scheduler_ensure_recurring_actions`. If the run it replaces was earlier, one push goes
     out at once.
  3. A crash while building a push is recorded as a failed push and follows the retry ladder. The log gets the
     error's class, file name and line, never its message: a message can hold customer data.
  4. **Test edit, named:** `test_ensure_scheduled_registers_daily_at_next_four_am_once` expected type `recurring`
     and an interval. That is the mechanism being replaced, so it now expects `cron` and the pattern; what it
     promises (the next 04:00, planned once, right group) is unchanged.
- **Rationale:** the settings screen promises 04:00, and the refund bug stayed hidden because a crash left no row.
- **Touches:** `plugin/specs/09-push-time-and-crash-reason.md`, `plugin/specs/02-push-scheduler-backfill.md`,
  `plugin/includes/Scheduler.php`, tests and CI as listed in specs/09 §4

## 2026-12-18 · specs/09: review of v0.1.0

- **Type:** contradiction
- **Trigger:** a fresh Opus review: no blockers, 5 gaps, 8 minor. The claims were checked in the Action Scheduler
  source before they were applied.
- **Decision:** applied in v0.2.0:
  1. The WordPress check could pass on the old code: Action Scheduler keeps the planned date of an action that
     runs early (`ActionScheduler_Abstract_Schedule::get_next()`). S6 now runs an overdue action, and first shows
     the old interval drifting.
  2. The push is planned as unique, so two admin requests at once cannot plan it twice.
  3. "Already right" compares the moment itself, not the clock time.
  4. The text no longer claims that a crash in the oldest-order lookup is logged.
  5. An anonymous error class would have put a full path in the log; only the part before the NUL byte is used.
  6. New rows S10 (clock changes) and S11 (a crashed history chunk); a half-hour time zone in S1.
- **Rationale:** each one was a check that proved nothing, or a sentence that was not true.
- **Touches:** `plugin/specs/09-push-time-and-crash-reason.md`, `plugin/includes/Scheduler.php`, the F2 tests

## 2026-12-18 · specs/09 OPEN-1: copy approved as written

- **Type:** gap
- **Trigger:** specs/09 §3.3: the line a shop sees when a push crashes needed Lasse's approval.
- **Decision:** Lasse, 2026-12-18: approved as written (he was shown the Dutch text).
- **Rationale:** screen text is the product owner's call.
- **Touches:** `plugin/specs/09-push-time-and-crash-reason.md` §3.3, §7

## 2026-12-18 · v1.3.1 released; specs/09 closed as v1.0.0

- **Type:** gap
- **Trigger:** the release record of specs/09 §6.
- **Decision:** released with Lasse's go, tag `v1.3.1` on 7133804; details in specs/09 §8. Both follow-ups of
  "v1.3.0 released" (same date) are closed with it. The live check on the Esoo shop is Lasse's, the next morning.
- **Rationale:** one release, one record.
- **Touches:** `plugin/specs/09-push-time-and-crash-reason.md`, `plugin/CLAUDE.md`, `README.md`
