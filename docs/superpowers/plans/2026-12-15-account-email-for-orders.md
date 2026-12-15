# miguel-woocommerce#72: send the customer's account e-mail for orders

Spec: sergen-docs `specs/github/miguel-woocommerce-72.md` (contract in `specs/SMP-29.md`).

## Goal

Miguel files an order under the e-mail the plugin sends. Send the WordPress account e-mail of the
order's customer instead of the billing e-mail, falling back to the billing e-mail for a guest order
or when the account e-mail cannot be had.

## Files

- `includes/class-miguel-order-utils.php`: `get_customer_email( $user_id, $fallback_email )`
  returns the user's e-mail when `get_user_by( 'id' )` finds the user and `is_email()` accepts the
  e-mail, else the fallback unchanged (today's handling of a missing or malformed billing e-mail).
  `get_email_for_order` calls it with `$order->get_user_id()` and the billing e-mail. Through
  `get_user_data_for_order` this covers the v2 order push, `user` of the orders API (list and
  detail) and the watermark of an existing order with no change of their own.
- `includes/api/v2/mappers/class-miguel-watermark-mapper.php`: `map_permission` (deleted order)
  calls `get_customer_email` with the permission's user and stored e-mail.
- The orders API's `billing` block keeps `get_billing_email()`.
- `docs/openapi.yaml`: `OrderUser.email` says which e-mail it is.
- `CHANGELOG.md`: an Unreleased bullet.

## Tests (written first, red before the change)

- `test-order-utils.php`: registered customer with another billing e-mail → account e-mail;
  missing user → billing e-mail; user with a malformed e-mail → billing e-mail (guest: the
  existing test).
- `test-order-mapper.php`: the pushed order's `user.email` of a registered customer.
- `test-orders-api.php`: `GET /orders` and `GET /orders/{id}` give the account e-mail as `user.email`
  and keep the billing e-mail in `billing`; a guest order gives the billing e-mail in both.
- `test-watermark-mapper.php`: an order of a registered customer is watermarked with the account
  e-mail, the same as `get_email_for_order`; a deleted order's permission of an existing user
  carries the account e-mail (existing test updated), of a missing user or a user with a malformed
  e-mail the stored e-mail. `test-download-v2.php`'s guest permission keeps the stored e-mail.

## Not in scope

No migration of older orders, no setting to switch the rule, no change in Miguel.
