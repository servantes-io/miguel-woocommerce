# Faster Miguel order create and coupon preview Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Measure where `POST miguel/v1/orders` and `POST miguel/v1/coupons/preview` spend their time and make the create cheaper on a large shop (GitHub issue 67).

**Architecture:** Four small shared helpers (`Miguel_Request_Timing`, `Miguel_Option_Lock`, `Miguel_Deferred_Emails`, `Miguel_Idempotency_Cleanup`) used by the existing create API, status writer and coupon preview; the product-code resolver keeps its map in a non-autoloaded option that is updated per product instead of deleted.

**Tech Stack:** PHP 8.1+, WordPress, WooCommerce (HPOS on and off), Action Scheduler, WP-Cron, PHPUnit through `scripts/phpunit_docker.sh`.

**Spec:** sergen-docs `specs/github/miguel-woocommerce-67.md` (contract: `specs/EMMA-505.md`, Shared contract).

## Global Constraints

- No change to the `miguel/v1` routes, request or response shapes, or the idempotency behaviour Miguel relies on: the same key gives the same order, 409 `idempotency.in_progress` while a create runs, `GET orders/lookup`.
- HPOS compatibility kept.
- Timing lines go to the WooCommerce logger, source `miguel`, always on (`Miguel::log`), never behind `miguel_enable_debug_log`.
- Stale lock limit: `Miguel_Order_Create_Api::LOOKUP_LOCK_FRESH_SECONDS` (600 s) for create and status locks alike.

## Review Focus

- A create that fails validation or answers a replay still writes its timing line (status 4xx / 200), with the steps it did not reach shown as `-`.
- A status change on an order whose e-mails carry objects other than an order or a product (a third-party e-mail action) is sent at once rather than lost.
- A product save while the map has never been built writes nothing (no partial map that would hide every other product).
- A product whose parent changes its SKU: the variations' entries are refreshed with it.
- The clean-up never deletes a lock or result younger than the retention limit, nor an option it cannot date.

---

### Task 1: Timing line for create and preview

**Files:**
- Create: `includes/class-miguel-request-timing.php`
- Modify: `includes/class-miguel.php` (include), `includes/class-miguel-order-create-api.php` (`create_order` becomes a wrapper around the old body), `includes/class-miguel-coupon-preview-api.php`
- Test: `tests/unit/test-request-timing.php`

**Interfaces:**
- Produces: `new Miguel_Request_Timing( string $what, string[] $steps )`, `begin( string $step )`, `end( string $step )`, `log( int $status, string $suffix = '' )` writing one `Miguel::log` info line: `<what> <status><suffix>: to_handler 0.012 s, <step> 1.234 s | -, ..., total 2.345 s`.
- Create steps: `prepare` (payload preparation incl. product-code resolution), `wc_create`, `post_create` (pricing, meta, note, e-mail queue). Preview steps: `prepare` (line resolution), `price`.

- [ ] Tests (spy logger as in `test-pickup-point.php`): `test_create_writes_one_timing_line_with_every_step`, `test_a_refused_create_still_writes_its_timing_line` (missing key → 400 line with `wc_create -`), `test_preview_writes_one_timing_line`.
- [ ] Run, see them fail; implement; run, see them pass; commit.

### Task 2: Atomic idempotency locks, status-lock takeover

**Files:**
- Create: `includes/class-miguel-option-lock.php`
- Modify: `includes/class-miguel-order-create-api.php` (use it; `stale_lock_value` / `release_stale_lock` move into it), `includes/class-miguel-order-status-writer.php`
- Test: `tests/unit/test-order-create-stale-lock.php`, `tests/unit/test-order-status-stale-lock.php`

**Interfaces:**
- Produces: `Miguel_Option_Lock::acquire( string $option ): bool` (one `INSERT IGNORE` of `time()`, autoload off, `notoptions` and option cache cleared; true only when this call inserted the row), `Miguel_Option_Lock::stale_value( string $option, int $max_age ): ?string`, `Miguel_Option_Lock::release_if( string $option, string $value ): bool`.

- [ ] Test `test_a_create_that_lost_the_race_answers_in_progress`: lock row inserted directly, the lock name put in the `notoptions` cache (the other request's stale view that makes `add_option` skip its check), create → 409 `idempotency.in_progress`, no order made.
- [ ] Tests `test_a_status_lock_left_by_a_dead_change_is_taken_over` (lock an hour old → 200, lock released) and `test_a_fresh_status_lock_is_in_progress` (409).
- [ ] Run, fail; implement; pass; commit.

### Task 3: Lookup by a key-to-order record

**Files:** Modify `includes/class-miguel-order-create-api.php`; Test `tests/unit/test-order-lookup-api.php`

- Record: option `miguel_order_idem_order_<sha256(key)>` = `array( 'order_id' => int, 'created_at' => time() )`, written (autoload off) where `_miguel_idempotency_key` meta is written. `find_order_created_with_key` reads the result option, then the record; no `wc_get_orders` meta query.

- [ ] Test `test_lookup_of_an_unknown_key_runs_no_meta_value_query` (`query` filter collects SQL containing `meta_value`; assert none, 404).
- [ ] Existing `test_lookup_finds_the_order_by_its_meta_when_the_stored_result_is_gone` and the stale-lock replay test keep passing through the record.
- [ ] Run, fail; implement; pass; commit.

### Task 4: Deferred WooCommerce e-mails

**Files:**
- Create: `includes/class-miguel-deferred-emails.php`
- Modify: `includes/class-miguel.php` (include, register the send hook), `includes/class-miguel-order-create-api.php`, `includes/class-miguel-order-status-writer.php`
- Test: `tests/unit/test-deferred-emails.php`

**Interfaces:**
- Produces: `Miguel_Deferred_Emails::ACTION = 'miguel_send_deferred_email'`, `begin()` / `end()` (nestable; swap `WC_Emails::send_transactional_email` / `queue_transactional_email` on every `woocommerce_email_actions` action except `woocommerce_created_customer` for `capture`, and back), `capture( ...$args )` (orders and products become `array( 'miguel_order' => id )` / `array( 'miguel_product' => id )`; any other object → send now), `send( string $filter, array $args )` (restore objects, `WC_Emails::send_queued_transactional_email`), `register_hooks( Miguel_Hook_Manager_Interface )`.

- [ ] Tests: `test_create_sends_no_email_and_queues_them` (processing order: MockPHPMailer empty, an `ACTION` pending in group `miguel`), `test_queued_emails_go_out_when_the_action_runs` (run the pending actions' args through `send` → customer and admin mails), `test_status_change_queues_its_email` (status writer `completed`), `test_hooks_are_restored_after_the_request`.
- [ ] Run, fail; implement; pass; commit.

### Task 5: Product-code map updated per product

**Files:** Modify `includes/class-miguel-product-code-resolver.php`; Test `tests/unit/test-product-code-resolver.php`

- Map in option `miguel_product_code_map` (autoload off): `array( 'suffix', 'built_at', 'entries' )`. Hooks mark product ids dirty (`refresh_for_meta`, `refresh_for_status`, `refresh_for_deleted_post`); dirty ids (and their variations) are applied once, at `shutdown` or before the next read, to a stored map with the current suffix; none is applied to a missing map.
- Rebuild when missing, of another suffix or older than `CACHE_TTL`: only the request that `Miguel_Option_Lock::acquire( 'miguel_product_code_map_rebuild' )` (stale after 600 s) rebuilds and stores; the others use the stored map of the same suffix, or build their own without storing when there is none.

- [ ] Tests: `test_saving_a_product_keeps_the_other_codes_without_a_rebuild` (zero catalogue queries, old code gone, new code resolves, other product resolves); `test_a_rebuild_in_progress_leaves_the_others_on_the_previous_map` (expired map + held rebuild lock → zero catalogue queries); existing cache tests keep passing.
- [ ] Run, fail; implement; pass; commit.

### Task 6: Scheduled clean-up of idempotency options

**Files:**
- Create: `includes/class-miguel-idempotency-cleanup.php`
- Modify: `includes/class-miguel.php` (include, cron hook, `init` schedule, deactivation)
- Test: `tests/unit/test-idempotency-cleanup.php`

**Interfaces:**
- Produces: `HOOK = 'miguel_idempotency_cleanup'`, `RETENTION = 30 * DAY_IN_SECONDS`, `run()`, `schedule()` (daily), `deactivate()`.
- Prefixes `miguel_order_idem_result_`, `miguel_order_idem_lock_`, `miguel_order_idem_order_`, `miguel_order_status_idem_result_`, `miguel_order_status_idem_lock_`; age from `created_at` / `updated_at` / the lock's time; undatable rows kept. Batches of 500 by `option_id`; a run past 20 s schedules a single follow-up a minute later.

- [ ] Tests: `test_old_idempotency_options_are_removed` (each prefix, old and young: old gone, young kept, unrelated option kept), `test_the_clean_up_is_scheduled_daily`.
- [ ] Run, fail; implement; pass; commit.

### Task 7: Release 1.13.0

- [ ] `miguel.php` Version, `readme.txt` Stable tag and changelog, `CHANGELOG.md` entry; full suite with `scripts/phpunit_docker.sh`; commit. The `v1.13.0` tag is pushed after merge.
