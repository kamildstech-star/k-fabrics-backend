# Checkout and fulfillment

## Configure before taking real orders

- Deploy the backend and storefront together. Run Laravel migrations on the production database, never the old bundled SQLite file. Run DB backups and test a restore first.
- Set `CHECKOUT_COD_MODE=manual` for the staff-confirmed pilot. Record whether staff contacted the customer before use of the **Confirm order** action. To require delivery-provider-backed verification use `CHECKOUT_COD_MODE=otp` only after staging tests and credentials are in place. Use `disabled` to remove COD.
- Set `CHECKOUT_BANK_TRANSFER_APPROVED=true` only after the store verifies the merchant account, and set `CHECKOUT_BANK_TRANSFER_INSTRUCTIONS` to the verified customer-facing instructions. Without both, checkout blocks tailored and mixed bags, while ordinary ready-to-wear COD can still work. For new tailored orders, only bank transfer is supported: verify the 50% advance before work and the remaining balance before dispatch.
- Public catalog and tailoring-service responses expose only the availability flag. The quote shows advance and balance without any bank account details. The accepted order response shows approved instructions and the current amount to transfer; private token-based tracking shows only the outstanding advance/balance, not bank instructions or customer details. Ask the buyer to confirm the remaining balance through the store’s verified contact channel and reuse the same order reference when paying.
- Set `CHECKOUT_DELIVERY_CITIES` to comma-separated city labels only after checking coverage with your own courier. List the authoritative customer-facing labels, not speculative locations or delivery times. A blank list keeps manual coverage: staff must verify the customer's address and courier coverage before confirming or dispatching. When a verified list is configured, new orders outside it are rejected. Deploy the latest config cache after changing the setting.
- Keep `APP_KEY` stable and secret. It protects tracking and checkout retry keys. If rotation is necessary, have support reissue existing tracking codes or verify orders manually; pre-migration orders have no self-service code.
- Existing tailoring orders are assigned the existing 50% advance rule and their linked measurements copied into snapshots. Reconcile existing payments from real records before relying on the ledger or moving existing orders through the new gates. No historical payments are fabricated or automatically marked received.
- Store design references on the private local disk (persistent and shared if using multiple backend instances). Do not serve older public uploads: locate, migrate and delete them from public storage under the shop's retention process. Only new private storage keys can be served in authenticated tailor sheets.

## Operator flow

1. Open the new order in Filament. Verify the COD order with the customer. For bank transfer, match the actual external bank reference and amount before confirmation.
2. Use **Record verified payment / refund** for a receipt; a payment entry records an external action and does not move money. Use unique references; the linked Payments section lists amounts, transaction times and staff.
3. Use **Confirm order**. For tailoring, record when the customer fabric has been received, verify the advance, then move each tailoring request through one stage at a time. Custom-fit variants use atelier fabric, so their inbound step is already recorded.
4. Use **Update fulfillment** to pack, dispatch and mark delivery. All stitching lines must be ready to pack. The verified remaining bank transfer balance is required before dispatch. Record applicable courier details in the order.
5. Use **Cancel order** before tailoring or dispatch begins. This releases reserved standard stock and the coupon once. Staff should review old pending orders and cancel stale requests after confirming shop policy. A return may be damaged; stock is not automatically added back after return. Once a cancelled or returned payment has actually been refunded, record the refund reference in the ledger.

## API contract

- GET `/api/v1/checkout/delivery` returns only the operator-approved city labels and their IDs when configured, or an empty list with manual coverage. It also returns the backend’s standard shipping fee and free-shipping threshold. It does not imply an SLA or guarantee delivery to every location.
- POST `/api/v1/checkout/quote` returns authoritative PKR prices, shipping, coupons, advance and supported payment methods. Invalid coupons return a validation error. Quotes do not reserve stock.
- POST `/api/v1/orders` recalculates inside the reservation transaction. Send a fresh random `Idempotency-Key` per distinct checkout and keep that key on a genuine retry. Exact replay returns 200 with the same order and tracking code; a changed checkout under the same key is rejected. Submit `expected_total_amount` from the latest accepted quote to prevent silent repricing.
- Multiple standalone bookings use `standalone_stitchings`. Attach design references as multipart `design_reference_images[index]`. Only validated JPG, PNG and WebP files are accepted, up to 5 MB per booking. Proxy upload limits should be set slightly above the maximum permitted request.
