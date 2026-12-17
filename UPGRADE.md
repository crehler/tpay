# Upgrade notes

## Upgrading from TpayShopwarePayment (legacy plugin) / Shopware 6.6 → 6.7

After the plugin update (on every environment, including production) run:

```bash
# 1. gateway transaction id (legacy key → crehler_payment_gateway_id)
symfony console crehler:tpay:migrate-legacy-transaction-ids --dry-run   # counts + 3 sample ids, no writes
symfony console crehler:tpay:migrate-legacy-transaction-ids             # copy the key

# 2. native captures for historical payments (needs the key from step 1)
symfony console crehler:tpay:migrate-legacy-captures --dry-run          # per-state counts + 3 sample ids, no writes
symfony console crehler:tpay:migrate-legacy-captures                    # create captures (default states: paid, refunded_partially)

# 3. refund history kept in custom fields (optional; queries the Tpay API per transaction)
symfony console crehler:tpay:migrate-refunds --dry-run                  # counts + 3 sample ids, no API call, no writes
symfony console crehler:tpay:migrate-refunds
```

The first command copies `tpay_shopware_payment_transaction_id` (legacy plugin) into
`crehler_payment_gateway_id` (read by CrehlerTpay and CrehlerPaymentBundle) on LIVE order transactions
of Tpay payment methods. It is safe to re-run; the legacy key is left in place.

### Captures of historical payments (`crehler:tpay:migrate-legacy-captures`)

The admin refund tab ("Zwroty płatności") and the native refund flow hang every refund on an
`order_transaction_capture`. For new payments CrehlerPaymentBundle creates it when the transaction
enters `paid` (`CreateCaptureOnPaidSubscriber` → `CaptureManager`: one capture per transaction,
state `completed`, amount = transaction amount, external reference = Tpay transaction id).
Transactions paid before the upgrade never passed that transition, so the tab shows
"Brak rozliczenia (capture) dla tej transakcji" and refunds are impossible.

The command creates the same capture for LIVE transactions of Tpay payment methods that have
`crehler_payment_gateway_id` and no capture yet. It is idempotent (every insert re-checks that no
capture exists), batches by primary key (`--batch-size`, default 500) and writes via DBAL, so no
flows or indexers fire. Created captures carry `customFields.crehler_tpay_legacy_capture = true`;
`--revert` (with or without `--dry-run`) deletes those of them that have no refunds.

States (`--states`, default `paid,refunded_partially`):

- `paid`, `refunded_partially` — paid in full, so a full-amount capture is correct. For
  `refunded_partially` the already refunded part is known to the refund module only after
  `crehler:tpay:migrate-refunds` recorded it — check the Tpay panel before refunding such orders.
- `refunded` — opt-in (`--states=paid,refunded_partially,refunded`). Without a recorded refund
  history the capture would expose the full amount as refundable again (double-refund risk).
  `crehler:tpay:migrate-refunds` creates the capture itself for transactions it migrates.
- `paid_partially` — rejected: no Tpay code path produces it and the captured amount is unknown.

Run it before `crehler:tpay:migrate-refunds`: refunds are attached to the capture (the refund
command would otherwise create it lazily, one DAL write per transaction).
