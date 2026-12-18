# 07 · Product categories in the catalogue (contract v1.3) spec v1.0.0

> Template version: spec-system 1.1.0. Status: **v1.0.0, released as plugin v1.3.0 on 2026-12-18
> (§13). v0.4.1, 2026-12-16 (Opus): P12 depends on `specs/08` phase F1
> (the refund fix, released in the same v1.3.0); nothing else changed. v0.4.0, 2026-12-07 (Opus): review of v0.3.0 (a Sonnet fact
> pass and an Opus judgement pass; 1 blocker, 8 gaps, 9 gate points, 10 minor, each verified and applied;
> DECISIONS 2026-12-07 "specs/07: review of v0.3.0"); copy approved (OPEN-1 closed). v0.3.0, 2026-12-07:
> Lasse replaced option B with
> option A (DECISIONS 2026-12-07 "specs/07: option A replaces option B"): only published products carry
> categories, so the old phase P12 (sold products outside the published list) is gone and the release is
> now P12. v0.2.0, 2026-12-06: written from Lasse's answers of 2026-12-06 and the writer's calls; review
> pass 1 (2 blockers, 5 gaps, 3 contradictions, 9 gate points, 10 minor; all verified and applied). The
> ledger entries of 2026-12-06 stay as written; the 2026-12-07 entry says which of their points no
> longer apply.**
> Release target: plugin **v1.3.0**, contract **"1.3"**. Phases **P11, P12**.
> Launch Hub counterpart: launch-hub repo `specs/33-analytics.md` §3.5 "Ingest contract 1.3" (v0.3.3,
> the version that closes its OPEN-2 with option A; base Launch Hub `main` 599f82a). That spec owns what
> the Hub accepts; this one owns what the shop sends.
>
> **Build order (Lasse, 2026-12-06): Launch Hub first.** The Hub's specs/33 phases and its release
> **v1.18.0** come first; P11 starts only after Hub v1.18.0 is live in production.
>
> **Not to be confused with** `specs/06` (product ids and the catalogue, contract 1.2, phases P8-P10,
> plugin v1.1.0), Launch Hub's own `specs/34` (released as Hub v1.17.0) or Launch Hub's phase **Y0** (the
> first Hub phase of specs/33). Phase labels here are plugin phases **P11-P12**; the Hub's are **Y0-Y4**.
> **P12 in this version is the release**; in v0.2.0 it was "sold products outside the published list",
> which no longer exists.

---

## 0. Reading order

| File | Read when |
|---|---|
| `plugin/CLAUDE.md` | Automatically. Ground rules: additive contract only, no customer data, ask Lasse on ambiguity |
| `DECISIONS.md` (repo root) | Before any phase; the entries dated 2026-12-06 and 2026-12-07 "specs/07: ..." |
| This spec | Building any phase |
| `plugin/specs/06-catalogue-and-product-ids.md` | Before P11: the catalogue as it is (published only, newest 500, omitted when empty) |
| `plugin/specs/00-architecture.md` §2, §5 | Before P11: the contract copy that gets an "Amended by specs/07" note like the specs/06 one (the JSON copy itself is not edited), what the plugin never does |
| `plugin/includes/CatalogueSource.php`, `PayloadBuilder.php`, `StatusStore.php` (`recordAttempt` notes), `SettingsPage.php` (the Actions card) | Before P11 |
| `plugin/tests/bootstrap.php`, `tests/Unit/Schedule/SchedulerTest.php` | Before P11: the unit suite drives `pushRange` with stubbed WooCommerce functions |
| `plugin/tests/cli/phase9-check.php`, `phase3-check.php` (the `pre_http_request` capture), `phase4-check.php` (settings set-up), `phase5-check.php` (loading the `.mo`), `.github/workflows/ci.yml`, `.github/workflows/gate6.yml`, `.wp-env.json` | Before P11: the wp-env gate patterns you copy, and the pins you move (§4) |

---

## 1. Goal and context

**What this feature is.** Launch Hub is getting an **Analyse** page that looks at all creator shops
together. It sorts products into product groups (Hoodies, T-shirts, ...) through each shop's own
**WooCommerce product categories**: in Launch Hub a person links each shop category to a group once.
The plugin therefore starts sending, for every product in the catalogue, the categories that product
is in. That is contract **1.3**: one new key, `categories`, on each `catalogue[]` entry.

**Published products only (Lasse, 2026-12-07, option A).** The catalogue keeps carrying **published**
products only (specs/06 §2, unchanged). What Lasse needs is that a product's categories do not
disappear when it is later set to draft, private or trash. That already holds: Launch Hub keeps the
category links of a product that is missing from a push ("a product missing from the push keeps its
links", Hub specs/33 §3.5). So a product that was published during at least one push after the update
keeps its last-sent categories in Launch Hub for good, whatever happens to it in the shop afterwards.
The gaps Lasse accepted: a product unpublished before any push after the update (all products older than
the update that are no longer published, and one published and unpublished between two pushes) has no
categories in Launch Hub and shows "Geen groep" in Analyse until somebody pins it to a group there.

**What success looks like in plain language.** After Hub v1.18.0 is live and the Esoo shop has updated
to plugin 1.3.0, the next push (the nightly one at 04:00 or "Push now") sends Esoo's categories. In
Launch Hub › Analyse › Groepen beheren, Lasse sees Esoo's categories (today Esoo uses "Kleding") with
their product counts; the default category ("Geen categorie" on Esoo) is there if a product is in it,
and starts as "Negeren"; a category whose name matches an existing group (ignoring case and spaces) is
already linked. Nothing in the shop changes, and the push log shows no warnings.

**Where it sits.** `CatalogueSource` (reads each product's categories), one new pure class
(`CategoryList`), `PayloadBuilder` (contract "1.3"), one line of copy on the settings screen, and the CI
pins. **Must not touch:** the counting definitions (specs/00 §4), `PeriodAggregator`, `OrderSource`,
`Scheduler`, the order-line payload (`periods[]`), which products the catalogue holds (specs/06 §2), the
connectivity test, the schedule, the retry ladder, the update channel.

---

## 2. Out of scope / do NOT do

- Do NOT change anything in `periods[]`. Categories travel on `catalogue[]` entries only (Hub specs/33
  §3.5 reads them nowhere else).
- Do NOT change which products the catalogue holds: published, parent-level types, newest 500 (specs/06
  §2). No draft, private, pending or trashed product is ever sent, sold or not (Lasse, 2026-12-07). Old
  products that are no longer published are pinned by hand in Launch Hub.
- Do NOT send a category hierarchy, slugs, descriptions, images, tags, attributes or brands. A parent
  category is just another category the product may be in; the plugin sends exactly the categories the
  product itself is assigned to (`get_category_ids()`), under each category's own name, nothing inherited
  (Lasse, 2026-12-07: "ticked ones, own name"; recorded in DECISIONS 2026-12-07 "specs/07: review of
  v0.3.0"; Hub specs/33 §2 reads a parent category the same way).
- Do NOT add categories for the deleted-products bucket (`wc:0`): it has no product and is never a
  catalogue entry.
- Do NOT add a new schedule, job, button or setting. Categories ride on the existing push, as the
  catalogue does.
- Do NOT write anything into the shop: no term created, renamed or assigned.
- Do NOT ask anybody to press "Push history" after the update **for the categories**: every push already
  carries the whole published catalogue. (v1.3.0 does ask for it once, for the refund fix: `specs/08` §7.)
- Do NOT bump the plugin version before P12 (one version, one delivery; P11 is pushed to `main` without a
  release, which no shop picks up: shops update from GitHub **releases** only).
- Do NOT modify or delete an existing test to make a gate pass. The four expected edits are named in §9;
  additive stubs in `tests/bootstrap.php` are allowed (§3.1).
- Product names keep today's handling (`$product->get_name()`, specs/06 §2). The entity decoding of §3.3
  applies to category names only; if the P11 check shows a product name arriving with entities, that is a
  `DECISIONS.md` gap entry and a question to Lasse, not a silent fix here.

---

## 3. Contracts

### 3.1 Files created or modified

| Path | What | New/mod | Phase |
|---|---|---|---|
| `plugin/includes/CategoryList.php` | pure: one product's terms → valid `categories` entries + skip/cap facts; the per-push distinct cap (§3.3, §3.5) | new | P11 |
| `plugin/includes/CatalogueSource.php` | adds `categories` to every entry, applies the distinct cap, collects the notes (§3.3, §3.5); `priceOf()` returns null for any non-numeric raw price (§3.4) | mod | P11 |
| `plugin/includes/PayloadBuilder.php` | `'contract' => '1.3'`; docblocks name contract 1.3 | mod | P11 |
| `plugin/includes/SettingsPage.php` | the catalogue description line (§3.6) | mod | P11 |
| `plugin/languages/launchup-sales-connector-nl_NL.po` + `.mo` | the new line in Dutch (§3.6), `.mo` compiled with `plugin/scripts/po2mo.php` | mod | P11 |
| `plugin/tests/Unit/Engine/CategoryListTest.php` | §7 rows tagged P11, unit | new | P11 |
| `plugin/tests/cli/phase11-check.php` | wp-env gate P11 (§6) | new | P11 |
| `.github/workflows/ci.yml` | one step "Gate 11" after "Gate 9"; the job name and the pin comment ("WP 7.1 + WooCommerce 11.1.0", "#7.1") follow the pin move | mod | P11 |
| `plugin/tests/bootstrap.php` | additive stubs only (a WooCommerce or WordPress function the new code calls in the unit suite), no existing stub changed | mod | P11 |
| `plugin/tests/Unit/Push/PushClientTest.php`, `plugin/tests/cli/phase3-check.php`, `plugin/tests/cli/phase9-check.php`, `plugin/tests/fixtures/expected-payload.json` | the named contract edits "1.2" → "1.3" (§9) | mod | P11 |
| `.wp-env.json`, `.github/workflows/gate6.yml` (edited for consistency, not run in P11: it is a manual `workflow_dispatch` gate, specs/04), `plugin/readme.txt` and the plugin header "WC tested up to" (major.minor, `11.3`; WordPress "Tested up to" stays `7.1`, major.minor), `plugin/CLAUDE.md` baseline line, `README.md` (the `.wp-env.json` row) | the pin move to the newest stable pair (§4); `specs/05` line 8 and old changelog lines are history and stay | mod | P11 |
| `plugin/specs/00-architecture.md` §2 | an "Amended by specs/07" note under the specs/06 note (the copy stays a copy) | mod | P11 |
| `plugin/specs/06-catalogue-and-product-ids.md` §5 | "categories and tags" → "tags (categories: specs/07)" | mod | P11 |
| `plugin/launchup-sales-connector.php` (header `Version:` + `LUSC_VERSION`), `plugin/readme.txt` (Stable tag + changelog `= 1.3.0 =`) | 1.3.0 | mod | P12 |
| `plugin/specs/07-product-categories.md`, `plugin/CLAUDE.md` (index row status), `README.md` (Status) | §13 "As built", v1.0.0 | mod | P12 |
| `DECISIONS.md` | entries as the phases need them | mod | any |

### 3.2 The payload (contract 1.3)

Additive only: one key on each catalogue entry. Every other field keeps its specs/06 meaning.

```jsonc
{
  "contract": "1.3",
  "shop_identifier": "https://shopnaam.nl",
  "shop_name": "esoo Merch",
  "api_key": "lu_sk_…",
  "periods": [ /* unchanged */ ],
  "catalogue": [
    { "external_ref": "wc:1042", "name": "Hoodie zwart", "status": "publish", "price": 34.95,
      "categories": [ { "external_ref": "wc_cat:12", "name": "Hoodies", "is_default": false } ] },
    { "external_ref": "wc:1077", "name": "Sticker set", "status": "publish", "price": 4.95,
      "categories": [] }
  ]
}
```

- `contract` is `"1.3"` on every request the plugin sends, the connectivity test included (one constant,
  as with 1.2).
- **Every** catalogue entry carries `categories`, always an array, `[]` when the product has no valid
  category. Launch Hub replaces a product's category links with exactly the array it receives, so `[]`
  means "this product is in no category now" and clears the links; leaving the key out would mean "I did
  not look" and keep stale links (Hub specs/33 §3.5). The plugin never sends `null`.
- The catalogue is still **omitted** when it is empty (specs/06 §2, `PayloadBuilder`).
- **Hub limits the plugin stays inside.** Over these the whole push is refused with `LU-SAL-004` and no
  month is imported: at most **500** catalogue entries (already true, specs/06 §2); at most **50**
  categories per entry; a category `external_ref` at most 120 characters and a `name` at most 300
  characters (zod 4.6.7 counts code points, not UTF-16 units). Over these the Hub skips a category and
  answers with a warning: a name of 0 or more than 200 characters after trim (Hub specs/33 §3.5: `btrim`,
  spaces only, and `char_length`, code points), a ref not matching
  `^wc_cat:[0-9]+$`, more than **500 distinct categories in one push**. The plugin pre-checks all of them
  (§3.3, §3.5), so a correct push carries no category warning.
- **`categories` is always a JSON array.** Every `categories` value is a PHP list (`array_is_list()` is
  true): built with `$out[] = ...`, or passed through `array_values()` after any filter or unset. A PHP
  array with gaps in its keys encodes as a JSON **object**, and the Hub refuses the whole push
  (`LU-SAL-004`). This holds after the 50 cap, after skipping and after the distinct cap.
- **Deploy order is a convenience, not a safety rule.** A Hub before v1.18.0 accepts any `contract`
  string up to 10 characters and silently drops the unknown `categories` key, so a 1.3 push to an older Hub imports its
  months exactly as 1.2 did. The release still waits for v1.18.0 (Lasse's build order) so the live check
  of P12 can see the categories arrive.

### 3.3 The categories of one product (P11)

`CatalogueSource` reads, per product, `$product->get_category_ids()` and each term's raw name from
`product_cat` with `get_term( $id, 'product_cat' )->name` (default filter `raw`). Never
`get_term_field()` (its default context `display` adds curly quotes and escaping), `single_term_title()`
or `wc_get_product_category_list()`. One lookup per distinct term per push: a per-push map term id →
raw name, held by the `CatalogueSource` instance, never static; a term id that no longer resolves is
dropped silently, it has no name to send. It reads the default category once per
push: `(int) get_option( 'default_product_cat', 0 )` (0 = none). It calls the pure

```php
CategoryList::forProduct( int $productId, array $terms, int $defaultTermId ): array
// $terms: list of [ 'id' => int, 'name' => string (raw, as WordPress stores it) ]
// returns [ 'categories' => list<array{external_ref:string,name:string,is_default:bool}>,
//           'skipped'    => list<int>   (term ids skipped for their name),
//           'capped'     => int         (number of valid categories before the cap, 0 when not capped) ]
```

with these rules, in this order:

1. **Ids**: keep positive integers only; remove duplicates; sort ascending (deterministic payloads, one
   rule for the cap).
2. **Name decoding**: when a term is saved, WordPress writes `&`, `<` and `>` as HTML entities
   (`T-shirts &amp; tops`; quotes stay as typed, and existing entities are not encoded twice, so an
   entity a person typed, such as `&eacute;`, is stored as typed and the shop shows `é`). Decode once with
   plain PHP `html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' )` (no WordPress call: the class
   stays pure), then `trim()` (PHP's default set: space, tab, newline, carriage return, NUL, vertical tab;
   nothing else, so a name of only no-break spaces is kept and sent; the Hub's `btrim` removes plain
   spaces only and agrees). This gives what the shop shows, for what WordPress encoded and for what a
   person typed as an entity.
3. **Valid name**: valid UTF-8 (`preg_match( '//u', $name )` is `1`), no NUL byte anywhere (`false ===
   strpos( $name, "\0" )`: Postgres `jsonb` refuses `\u0000`, which would cost the Hub's product and
   category update on every push), and 1 to **200** code points after trim (the Hub's rule; count with
   `preg_match_all( '/./us', ... )`, not `mb_strlen`, so the pure tests need no mbstring). A category
   that fails goes to `skipped`. A name of at most 200 code points is always within the Hub's 300 limit
   (zod counts code points), so no second length rule is needed.
4. **Cap**: after skipping, at most **50** categories; the 50 with the lowest term ids are kept; `capped`
   is the count before the cap.
5. **Entry**: `external_ref` = `'wc_cat:' . $id` (always matches `^wc_cat:[0-9]+$`, at most 120
   characters), `name` = the decoded trimmed name, `is_default` = `$id === $defaultTermId` (a boolean,
   always present). `categories` is a list (§3.2).

**Notes** (local, in `CatalogueSource::notes()`, never in the payload; they reach the status log through
`StatusStore::recordAttempt`, as the 500 cap note does today). One note per **category**, not per
product, so a shop-wide problem stays one line: `category wc_cat:<id> skipped on <n> products: name not
sendable`; at most one cap note per push: `<n> products are in more than 50 categories; the 50 with the
lowest ids were sent`; and the distinct-cap note of §3.5.

### 3.4 `priceOf()` (P11 fix)

`CatalogueSource::priceOf()` returns `(float) $raw` only when `is_numeric( $raw )`, else `null`. Today
`get_variation_regular_price( 'min' )` returns `false` when a variable product has no visible variations
(all private, or none yet), and `(float) false` sends `0.0`, which the Hub stores over the product's list
price. "Null rather than 0" was already this function's rule; the fix makes it true. Found by review pass
1 of v0.2.0; kept under option A because a published variable product hits it too.

### 3.5 The distinct-category cap per push (P11)

The Hub processes at most **500 distinct categories per push** and skips the rest with a warning. A
catalogue of up to 500 products with up to 50 categories each can exceed that, so the plugin applies the
same rule first, in the pure

```php
CategoryList::capDistinct( array $entries, int $max = 500 ): array
// $entries: the catalogue entries, each with 'categories'
// returns [ 'entries' => list (same order and length), 'removed' => int (category occurrences removed) ]
```

Walking the entries in order (the catalogue's own order, newest first), the first `$max` distinct
`external_ref`s are kept; a category whose ref is not among them is removed from that entry's
`categories` (so an entry may end with `[]`; every `categories` stays a list, §3.2). The outcome on the Hub is the same as its own skipping,
without a warning. When `removed > 0`, one note: `<n> category links over the 500 categories per push
were not sent`. No Launch Up shop is near this today; the rule exists so the push log never shows a Hub
warning that the plugin could have prevented.

### 3.6 Settings screen copy (P11; approved by Lasse 2026-12-07, OPEN-1 closed)

The third description line under the Actions card (`SettingsPage.php`, DECISIONS 2026-09-11 "The action
buttons never said what they do") names the categories. Source English, shipped Dutch:

| | English (source) | Dutch (nl_NL) |
|---|---|---|
| Old | Either way the shop also sends its published products, so they can be given a royalty in Launch Hub before they have sold anything. | In beide gevallen stuurt de shop ook zijn gepubliceerde producten mee, zodat ze in Launch Hub een royalty kunnen krijgen voordat er iets van verkocht is. |
| New | Either way the shop also sends its published products with their categories, so they can be given a royalty and a product group in Launch Hub before they have sold anything. | In beide gevallen stuurt de shop ook zijn gepubliceerde producten met hun categorieën mee, zodat ze in Launch Hub een royalty en een productgroep kunnen krijgen voordat er iets van verkocht is. |

The old msgid leaves the `.po`. The new msgid stays on **one source line** together with its text
domain (`TranslationCoverageTest` scans line by line and would miss a split string). No dash in either
text.

### 3.7 Behaviour per push kind

| Push | Catalogue |
|---|---|
| Nightly 04:00 and "Push now" | published products, each with its categories |
| "Push history" (each backfill chunk) | the same, on every chunk (specs/06 §2, unchanged) |
| "Test connection" | none (unchanged) |

### 3.8 Privacy (specs/00 §5, CLAUDE.md ground rules)

Still no customer data, order ids, coupon codes or notes. Added: the ids and names of the categories of
**published** products, which the shop shows publicly (category archive pages, product pages).
"Published" is the post status, so it includes catalogue-hidden and password-protected products, which
specs/06 already sends; their categories go too, at the same privacy level as their names. A category
that only draft, private, pending or trashed products use is never sent (E8h). specs/06 §2's privacy line (no draft,
private or pending product leaves the shop) is unchanged.

---

## 4. Stack and versions

| | version | notes |
|---|---|---|
| WordPress | **7.0+** declared (unchanged); CI pin moves **7.1 → 7.1.5** (P11) | newest stable, checked 2026-12-07 against `api.wordpress.org/core/version-check/1.7` and the `WordPress/WordPress` tag `7.1.5` |
| WooCommerce | **11.0+** declared (unchanged); CI pin moves **11.1.0 → 11.3.1** (P11) | newest stable 11.3.1 (2026-11-19; requires WordPress 7.0, tested to 7.1.5), checked 2026-12-07 on `api.wordpress.org/plugins/info/1.2` |
| PHP | **8.1+** declared; CI 8.1 and 8.3 | locally a portable PHP 8.3 with Composer (`$PHP` and `$COMPOSER` below; their paths are in the operator's notes, not in this public repo) |
| Composer dev deps | as in `composer.lock` | no new dependency (specs/00: no build step) |

**Lasse, 2026-11-10 / 2026-12-07: the tested pair is the newest pair.** At the start of P11, check again
(the two URLs above). Move both pins together to the newest stable WordPress and WooCommerce that install
together: `.wp-env.json` (`core` `WordPress/WordPress#<tag>`, the WooCommerce zip URL), `gate6.yml`, the
`ci.yml` job name, `readme.txt` "Tested up to" and "WC tested up to" (major.minor, e.g. `11.3`), the
plugin header "WC tested up to", `plugin/CLAUDE.md`'s baseline line and `README.md`. Write a
`DECISIONS.md` `contradiction` entry first, as on 2026-09-11 (the pins again lag what a shop installs). If
the newest pair does not install together, keep the newest pair that does and write that down. The CI
run of P11 prints the versions it ran on (the existing "Say which WordPress and WooCommerce" step); those
lines are part of the gate. The declared floors (7.0 / 11.0) change only if the plugin starts using a
newer API, which this spec does not.

**The pin move goes first and alone, and never blocks the categories.** P11's first commit is the pin
move only (the §3.1 pin row and its `DECISIONS.md` entry). Push it and watch CI to the end before any
category code. If that run is red on an existing gate step: edit no test, fixture or include; `git
revert` the pin commit, push, write a `DECISIONS.md` `gap` entry quoting the failing step's log lines,
tell Lasse, and continue P11 on the old pins (the gate's version clause then reads "equal to the pins at
`<P11 base>`"); the pin move becomes its own follow-up, judged by Opus. If it is green, the category
commits follow on the new pins. Categories need nothing from WooCommerce 11.3: `get_category_ids()` is
old API.

---

## 5. Module linkage and extension points

```
Scheduler::pushRange                                          (unchanged)
  -> OrderSource -> PeriodAggregator -> $aggregates            (unchanged)
  -> CatalogueSource::products()                       WP      published query (unchanged)
       each product -> CategoryList::forProduct(...)   pure    (P11)
       all entries  -> CategoryList::capDistinct(...)  pure    (P11)
  -> PayloadBuilder::build(... $catalogue)             pure    contract "1.3"
  -> PushClient::push -> StatusStore::recordAttempt(..., $catalogue->notes())
```

- The rules live in the pure class, so PHPUnit proves them without WordPress; `CatalogueSource` only
  reads WooCommerce and calls it (the specs/00 §1 separation rule).
- **A future category-like field** (tags, brands) = a sibling of `CategoryList` and one more key on the
  entry, additive under a new contract number; `CategoryList` itself does not change.
- **One source per rule:** the name rule, the 50 cap and the 500 distinct cap only in `CategoryList`.
- **Deliberately not abstracted:** which products the catalogue holds stays inside `CatalogueSource` as
  today. Option B (sold products outside the published list) was specified and dropped (v0.2.0); if it
  comes back it is a new spec version with its own privacy review, not a hook prepared now.

---

## 6. Phased build sequence

**Local gate command (every phase, from `plugin/`; `$PHP` = PHP 8.1+, `$COMPOSER` = composer.phar; the
full output is printed in the conversation, unedited):**

```bash
"$PHP" "$COMPOSER" test && "$PHP" "$COMPOSER" lint; echo "GATE EXIT $?"
```

**CI gate (every phase):** the phase's commits are pushed to `main`. Fix commits are allowed (wp-env runs
only in CI, so a red wp-env step is fixed by another commit). The gate is the CI run of the phase's
**last** commit: `gh run list --commit <sha> --json databaseId,status,conclusion`, then `gh run watch <id>
--exit-status`, green including the wp-env job. Its proof lines are printed from the log:
`gh run view <id> --log | grep -E 'PHASE(0|3|4|5|9|11) OK|E(8[a-j]|10|13) ok|Z (7|11)\.[0-9]+(\.[0-9]+)*[[:space:]]*$'`
(the last alternative prints the two version lines of the step "Say which WordPress and WooCommerce this
actually ran on"; every log line starts with job, step and a timestamp ending in `Z`, so `^` never
matches. Tested against CI run 38045956828. The job name carries the declared pins and is a label, not
evidence).

**Red first.** The named tests are run and shown failing before the change (P11: E1, and
`PushClientTest` after its named `'1.3'` edit and before the `PayloadBuilder` change).

**Phase proof (unit).** After the gate: `"$PHP" "$COMPOSER" test -- --filter 'CategoryList' --testdox`.
Unit test methods are named after their row (`test_e1_...`), so the testdox output lists the E ids. The
wp-env rows are proven by their check script, which prints one line per row (`E8a ok`, ...) before its
final `PHASE11 OK`.

**Phase base.** P11 waits for Launch Hub v1.18.0, so other commits may land on `main` before it. At P11
start, print `git rev-parse HEAD` as `<P11 base>`; the scope diff and the anti-regression clause count
from there.

**Anti-regression.** No test or fixture that exists at `<P11 base>` is skipped, deleted or loosened.
Expected named edits: the four of §9, nothing else; `tests/bootstrap.php` may only gain stubs. A failure
in another existing test or fixture: stop, write a `DECISIONS.md` `contradiction` entry quoting the
failing assertion, and ask Lasse. There is no fifth edit without his go.

**Commits.** On `main`, pushed (shops install releases only, so `main` is safe); no phase tag (P8-P10 had
none either). Release tag only in P12. The phase range is `<phase base>..<last phase commit>`.

### Phase P11 - Categories on published products

**Model:** Sonnet (no security, rights, RLS, migration or money logic; the only new outgoing data are
the category names of products already sent; the Opus conformance audit covers the rules that keep a
push from being refused). Stop and ask Lasse on: a red run after the pin move, any test or fixture edit
beyond §9, any change to which products or which terms are read. **Depends on:** Launch Hub
v1.18.0 live (Lasse's build order); the spec commit; OPEN-1 (copy) approved (closed 2026-12-07). **Build:** §3.2-§3.6, §4's
pin move (first, §4), the §3.1 rows tagged P11. **Owns:** E1-E11, E13. **Red first:** E1
(`CategoryListTest` fails: no class) and `PushClientTest` on `'1.3'`. **Gate class:** `auto`.

`phase11-check.php` (wp-env, CI) creates its own terms and products, as phase 9 does, and asserts, one
printed line per row:
- E8a: a published simple product in two categories carries both, sorted by id: the check creates the
  term `P11 Zulu` first and `P11 Alpha` second (name order is the reverse of id order, and WooCommerce
  returns terms by name), and the product carries `[Zulu, Alpha]`;
- E8b: a term created as `Kids' "Shirts" & Caps` arrives as exactly that (the check first asserts the
  stored raw name contains `&amp;` and both straight quote marks, so the decode and the raw read are
  really exercised);
- E8c: a variable product carries its parent's categories once;
- E8d: a product whose only category is the default carries it with `is_default` true;
- E8e: a product with no category carries `categories: []`. WooCommerce puts a product in the default
  category on save and re-adds it when `wp_set_object_terms()` empties the list (`WC_Post_Data::
  force_default_term`, checked in 11.3.1), so the check calls `wp_delete_object_term_relationships( $id,
  'product_cat' )` after `save()`, then `clean_post_cache( $id )`, and asserts `array() ===
  wc_get_product( $id )->get_category_ids()` before reading the catalogue. If that precondition fails,
  the check is at fault: write a `DECISIONS.md` gap entry; never change `CatalogueSource` to read terms
  another way;
- E8f: a product in 51 categories carries 50, and `notes()` holds the cap note;
- E8g: after `wp_update_term`, a NEW `CatalogueSource` instance in the same process returns the new name
  (catches a cache that outlives the push);
- E8h: a draft product, a private product and a trashed product, each in a category of its own that no
  published product uses, are absent, and so are their categories; every entry of `products()` has a
  `categories` key whose value is a list (`array_is_list`);
- E8i (real path): the check sets the plugin settings as `phase4-check.php` does, captures the request
  with `phase3-check.php`'s `pre_http_request` filter and runs the scheduler's push-now handler; in the
  captured JSON body `contract` is `"1.3"`, every catalogue entry's `categories` decodes to a JSON array,
  and the E8a product's categories are in id order;
- E8j: 11 published products, each in 50 categories of its own (550 distinct, created by the check):
  the catalogue holds exactly 500 distinct category refs and `notes()` holds the distinct-cap note; the
  check then deletes these products and terms;
- E10: a published variable product whose only variation is private: the check first asserts the fixture
  reaches the bug path (`get_regular_price()` is `''` and `get_variation_regular_price( 'min' )` is not
  numeric), then that `price` is null, not 0;
- E13: loading `languages/launchup-sales-connector-nl_NL.mo` as `phase5-check.php` does, `__( '<the new
  English line of §3.6>', 'launchup-sales-connector' )` equals the §3.6 Dutch text exactly.

**Gate condition (for `/goal`).**

```
The P11 local gate prints GATE EXIT 0 with its full output in this conversation; the red-first runs of
E1 and of PushClientTest on '1.3' are printed failing before the change; the unit testdox re-run lists
the E1-E7 and E11 methods as passed (E9 is proven by GATE EXIT 0, which runs PushClientTest, and by
PHASE3 OK); the CI run for the phase's last commit is green and its log lines, printed here, include
"PHASE11 OK" with the E8a-E8j, E10 and E13 lines, "PHASE9 OK" and "PHASE3 OK", and the two version lines
of the step "Say which WordPress and WooCommerce this actually ran on", ending in the versions recorded
in this phase's DECISIONS pin entry (not older than 7.1.5 / 11.3.1), or, if the pin move was reverted
under §4, equal to the pins at <P11 base> with that DECISIONS gap entry printed; the job name is a label,
not evidence; TranslationCoverageTest passes; no test or fixture that exists at <P11 base> is deleted or
skipped, and the only edits to existing tests are the four named in §9 (plus added stubs in
tests/bootstrap.php); git diff --stat <P11 base>..HEAD, printed, lists only §3.1 rows tagged P11 and
DECISIONS.md. Stop after 25 turns and report what is blocking.
```

**Conformance audit (Opus, `spec-conformance`).** "Review the P11 diff against plugin/specs/07 §3.2-§3.8,
§4 and §5: every catalogue entry carries categories, always an array; decoding, the name rule, the id
sort, the 50 cap and the 500 distinct cap live only in CategoryList, which imports nothing from
WordPress; which products the catalogue holds is unchanged (published only); notes are one per category,
one cap note and one distinct-cap note per push; no term is written; term lookups are cached per push;
priceOf never returns 0 for a missing price; contract 1.3 everywhere the plugin sends; the copy matches
§3.6 in both languages and the `.mo` is compiled; every `categories` is a list; names are read raw
(`get_term()->name`); both CI pins moved together in their own first commit and every file of the §3.1
pin row agrees; the four
named test edits change only the contract string. Report only gaps."

### Phase P12 - Release v1.3.0 and the live check

**Model:** Opus (production). **Depends on:** P11; `specs/08` phase F1 (gate green, audit done); Launch Hub
v1.18.0 live. **Gate class:** `manual`. Do
not set a /goal: each production step needs Lasse's go.

1. Bump to **1.3.0** (plugin header `Version:`, `LUSC_VERSION`, `readme.txt` Stable tag and a
   `= 1.3.0 =` changelog entry in the house style, naming the categories and the refund fix of `specs/08`);
   local gate; commit; push; CI green (as §6).
2. Confirm with Lasse that Launch Hub v1.18.0 is live (its release record). STOP for Lasse's go.
3. Tag `v1.3.0`, push the tag; watch `release.yml` to green; check the release has the zip asset and the
   zip's `launchup-sales-connector.php` says 1.3.0.
4. After the step below, also press **Push history** once and check that every `backfill` row and the closing
   `manual` row show HTTP 200 (`specs/08` §7: the refund bug can have left an older month wrong without a
   sign). Lasse updates the Esoo shop (Dashboard › Updates, or the plugin's update link) and presses **Push
   now**. The status log's last line: success, no `WARNINGS`, no `NOTES` (Esoo has fewer than 500
   products and no category over the limits; any note is a finding to explain before P12 ends).
5. Read-only checks, numbers only:
   - On the shop: the product categories and, per published product, its categories (WP admin, or a
     read-only listing; nothing is written).
   - In Launch Hub, by Lasse in the Analyse page (Groepen beheren): Esoo's categories of published
     products are listed with product counts that match the shop. If Lasse wants database numbers too,
     the Hub repo's own release check does it (run by Lasse if the agent's production read is refused).
6. Reconcile: this spec gets §13 "As built" and v1.0.0; `CLAUDE.md` row status; `README.md` Status; the
   `DECISIONS.md` release record. Commit, push, CI green.

**Lasse's list after the release:**
- [x] (confirmed by Lasse, 2026-12-18) Analyse › Groepen beheren shows Esoo's categories with product counts; link them to groups.
- [ ] Old products that are no longer published show "Geen groep": pin the ones you care about (by your
      choice, 2026-12-07).
- [ ] Next time you unpublish a product that was published at a push after the update, check in Analyse
      that it keeps its group (the Hub keeps its links; no test product needed).

---

## 7. Edge cases and expected behaviour

| # | Case | Expected | Phase | Test |
|---|---|---|---|---|
| E1 | Normal product | terms 12 "Hoodies", 7 "Merch" → `[wc_cat:7 Merch, wc_cat:12 Hoodies]`, `is_default` false | P11 | `CategoryListTest::test_e1_*` |
| E2 | Entities | `T-shirts &amp; tops`, `&lt;b&gt;` decode to `T-shirts & tops`, `<b>`; a raw `"x"` and `'y'` stay as they are; `&amp;amp;` decodes once to `&amp;`; `Caf&eacute;` decodes to `Café` | P11 | `test_e2_*` |
| E3 | Names at the limits | empty after trim, 201 code points, invalid UTF-8, a NUL byte inside the name: each in `skipped`; 200 plain code points, 200 emoji and a name of one no-break space are sent; an invalid name whose id sorts before two valid ones → `categories` is a list of 2 (`array_is_list`) | P11 | `test_e3_*` |
| E4 | Over 50 | 51 valid → the 50 lowest ids, `capped` 51; 51 where the lowest id has an empty name → ids 2..51 sent, `skipped` [1], `capped` 0 (skipping comes before the cap) | P11 | `test_e4_*` |
| E5 | Duplicates and junk ids | id 12 twice, id 0, id -3 → one `wc_cat:12` | P11 | `test_e5_*` |
| E6 | Default category | the id equal to the default → `is_default` true; default 0 → all false | P11 | `test_e6_*` |
| E7 | No category | `categories: []` (key present, never null) | P11 | `test_e7_*` + E8e |
| E8 | In WordPress | E8a-E8j of the P11 check | P11 | `phase11-check` |
| E9 | Test connection | no catalogue, `"1.3"` | P11 | `PushClientTest` (named edit) + `phase3-check` |
| E10 | Price missing | a published variable product with no visible variation → `price` null, never 0 | P11 | `phase11-check` |
| E11 | Distinct categories cap | 3 entries with refs `[a,b]`, `[b,c]`, `[d]` and a cap of 3 → `[a,b]`, `[b,c]`, `[]`, `removed` 1; `[a,b]`, `[c]`, `[d,a]` with cap 3 → `[a,b]`, `[c]`, `[a]`, `removed` 1; same input with cap 500 → unchanged, `removed` 0; asserted with `assertSame` against list literals and `array_is_list` on every entry | P11 | `CategoryListTest::test_e11_*` + E8j |
| E12 | Product unpublished after a push | not sent any more; the Hub keeps its links (Hub specs/33 §3.5, the Hub's test) | P12 | Lasse's list (live, when it happens) |
| E13 | Dutch line compiled | the `.mo` returns the §3.6 Dutch text | P11 | `phase11-check` |

---

## 8. Errors

No new error code. The Hub's existing answers stay as specs/02 §3 maps them. The plugin's own guards
(§3.2 limits) exist so that `LU-SAL-004` never comes from a category and the Hub never skips one.
Category problems are local notes in the status log; a Hub warning (`categories not updated: ...` or
`categories: <n> skipped`) is logged as today and treated as a bug to find (specs/00 §2: any warning is a
bug).

---

## 9. Testing strategy

- **Pure (PHPUnit, `composer test`):** `CategoryListTest`; every §7 row marked so, methods named
  `test_e<n>_...`. Inputs are plain arrays; no WordPress.
- **Unit suite and the scheduler:** `SchedulerTest` drives `pushRange`, so `CatalogueSource` runs in the
  unit suite on stubbed WooCommerce functions. Where the new code calls a function that has no stub yet,
  add it to `tests/bootstrap.php` (additive only).
- **Translations:** `TranslationCoverageTest` (existing) proves the new line has a Dutch translation.
- **wp-env (CI only):** `phase11-check.php`, a new step in `ci.yml` in the "Gate N" naming, printing one
  line per row and then `PHASE11 OK`.
- **Named edits (the only expected edits to existing tests; each changes the contract string and
  nothing else):** `tests/Unit/Push/PushClientTest.php` (the `'1.2'` assert in
  `test_test_sends_empty_periods_with_shop_identity`), `tests/cli/phase3-check.php` (`contract must be
  1.2`), `tests/cli/phase9-check.php` (`catalogue requires contract 1.2`), `tests/fixtures/expected-payload.json`
  (`"contract"`). Each one encodes the contract number this spec changes; record them in the P11 commit
  message.
- **Live (P12):** the checks of §6 P12 steps 4 and 5.

---

## 10. Decisions ledger protocol

`DECISIONS.md` at the repo root, format in its header, append-only. Before implementing anything this
spec does not settle, or where it disagrees with the code or WordPress, write the entry first.

---

## 11. Open items

- **OPEN-1 (closed 2026-12-07):** Lasse approved the §3.6 copy (English and Dutch) as written.
- **OPEN-2 (closed 2026-12-07):** sold products that are no longer published. Lasse chose option A
  (published only; the Hub keeps the links of a product that drops out; old ones pinned by hand). DECISIONS
  2026-12-07 "specs/07: option A replaces option B".

---

## 12. Hand-off

After the spec review: a new session per phase, model per phase label (P11 Sonnet, P12 Opus), started
only when Launch Hub v1.18.0 is live. The hand-off names this file, its version, the exact phase heading
("Phase P11 - Categories on published products"), the base commit, and "not to be confused with" Launch
Hub's phases Y0-Y4, specs/06's P8-P10 and v0.2.0's P12 (sold products, dropped).

---

## 13. As built

**Released as v1.3.0 on 2026-12-18**, with the refund fix of `specs/08`.

- **P11** (2026-12-16): b9177c7 (pins, WordPress 7.2 + WooCommerce 11.3.2), c2f3cdb (categories), 6cd1c47, 29c1ecd;
  CI run 49919145588 green.
- **Before the release:** `specs/08` phase F1 (b8c4703), because P11's gate found that a refund made inside the
  window stopped the whole push.
- **P12:** bump 12f0fa0, CI run 49924246393 green; tag `v1.3.0` on that commit after Lasse's go; release run
  50268053705 green. The published zip was downloaded and compared: version 1.3.0, `includes/`, `languages/`,
  `readme.txt`, `uninstall.php` and the main file equal to the tagged source.
- **Live check on the Esoo shop** (Lasse, 2026-12-18): after the update, "Push now" and then "Push history"; every
  row (`manual`, `backfill`, closing `manual`) HTTP 200, no warnings or notes. Lasse confirmed that the
  categories arrive correctly in Launch Hub. The product counts were his check; the agent did not read
  production data.
- **A push without months still carries the catalogue.** `periods: []` is a connectivity test only when there is
  no catalogue either (read in Launch Hub's `sales-ingest`), so a shop without recent orders keeps its products
  and categories up to date.
- **Differences from this spec:** the pins are newer than §4 names (checked again at P11's start, as §4 asks);
  "Push history" was asked for once, for the refund fix (§2, `specs/08` §7).
