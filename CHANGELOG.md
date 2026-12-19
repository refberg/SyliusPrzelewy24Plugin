# Changelog

All notable changes are listed here. The plugin follows semantic versioning: features are deprecated in 1.x releases
and removed in 2.0.

## Unreleased

### Added

- Przelewy24 REST API v1 gateway (`refberg_przelewy24`) built on Sylius Payment Requests, without Payum.
- Shop and API checkout with redirect to the Przelewy24 payment page (`transaction/register`).
- Status check after the customer returns and signed notifications (`sign`, SHA-384), both based on the transaction
  read from the Przelewy24 API and checked against the payment; paid transactions are confirmed with
  `transaction/verify` only when they complete the payment.
- Full refunds from the admin panel (`transaction/refund`) with refund notifications; refunds made in the Przelewy24
  panel are recorded and subtracted from refunds requested by Sylius. After the `sign` check, the refund status and
  amount are read from the Przelewy24 API (`refund/by/orderId`), not from the notification body. A refund whose amount,
  currency or final status in the API differs from the signed notification (or, for a refund requested by Sylius, whose
  amount differs from the requested one) is not recorded. A refund made in the Przelewy24 panel that the API does not
  list for the transaction in the payment currency, without `requestId`, or larger than the payment, is not recorded
  either. When the API does not list a refund requested by Sylius or does not show the notified final status yet, the
  notification is retried and nothing changes. Refunds listed without `requestId`, a known status or an amount are
  skipped.
- The capture payment request is completed when the notification or the status check finds its transaction paid
  (verified or not); the status check also completes capture requests left processing for transactions that were
  already paid.
- A transaction paid after the Sylius payment was already completed by another transaction, failed or cancelled is
  logged as `critical` and recorded as a warning in the payment details.
- Cancelling a payment in Sylius closes its transactions: a later payment of them is never verified.
- Support for applications without the Sylius shop, admin panel or Twig Hooks.
- Documented limit: customer email addresses longer than 50 characters cannot pay with Przelewy24 (API limit).
- Support for Sylius 2.2.15+ and 2.3.5+, PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x.

### Changed

- Requires `sylius/sylius` 2.2.15+ or 2.3.5+, the first versions with the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18 and GHSA-rqvj-fxpc-7jc4 of 2026-12-17
  (Composer refuses to install the vulnerable versions).
- Conflicts with `api-platform/symfony` 5.1+. With API Platform 5.1.0 (released 2026-12-19) and Sylius 2.3.5, the
  `ApiPlatform\Metadata\UriVariablesFromIriInterface` alias points to the Sylius `IriConverter`, which does not
  implement that interface, so the service container is invalid (`lint:container` fails). The conflict will be removed
  once Sylius ships a fix.
- New optional last constructor arguments: `PaymentTransitionListener` (`EntityManagerInterface`; without it the stored
  payment state is not checked), `StatusPaymentRequestHandler` (`PaymentMethodRepositoryInterface`; without it every
  transaction is checked with the method of the payment request).
- `PaymentDetails::addTransaction()` has a new optional last argument `?string $methodCode`, stored as `method_code`
  of the transaction and read by `PaymentDetails::getTransactionMethodCode()`.

### Deprecated

### Fixed

- Cancelling a Przelewy24 payment in Sylius while a Przelewy24 notification changes the same payment no longer
  overwrites the state written by the notification (e.g. a paid payment saved as `cancelled`, with its transaction not
  marked as cancelled and no warning). The transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in
  the API) and nothing is saved. A refund in Sylius racing the notification of a full refund made in the Przelewy24
  panel may now fail the same way (HTTP 409) instead of completing without calling Przelewy24; the payment stays
  `refunded` either way. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch cancelled
  before the conflict may already be saved, the others (including the conflicting order) are not, and the next run
  finishes them. A paid payment protects the order from that run.
- The status check (the customer's return from Przelewy24 or the `status` payment request through the API) reads and
  verifies each transaction with the credentials of the Przelewy24 method that registered it, and a paid transaction
  restores that method on the payment. Before, the method of the payment request was used for all transactions of the
  payment, so after a switch between two Przelewy24 methods a paid transaction of the first method did not complete the
  payment (another merchant) or completed it without restoring its method and without the
  `paid_with_previous_payment_method` warning (the same merchant). Transactions registered before the plugin started
  storing their method, and transactions whose method was deleted, are handled as before. A transaction whose
  method is no longer a configured Przelewy24 method is skipped by the status check with a warning in the log.

### Removed
