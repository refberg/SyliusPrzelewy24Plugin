# Changelog

All notable changes are listed here. The plugin follows semantic versioning: features are deprecated in 1.x releases
and removed in 2.0.

## Unreleased

## 1.0.2 (2026-12-30)

### Fixed

- The status check continues with the older open Przelewy24 transactions of the payment when reading or
  verifying a newer one fails with an API error other than HTTP 404 (which was already skipped); before, a paid older
  transaction waited for its notification.

## 1.0.1 (2026-12-22)

### Fixed

- A `status` payment request created through the API with a different payment method than the one that registered the
  paid Przelewy24 transaction completes the payment and restores the paid method also when the customer had switched
  the order to another payment method. In 1.0.0 the API answered with HTTP 422 and the payment stayed `new`. The
  customer's return to the shop was not affected.

## 1.0.0 (2026-12-22)

First release.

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
  skipped. When the API answers HTTP 401 for `refund/by/orderId` (most likely the service is not enabled for the
  account; rejected credentials give the same answer and are not told apart), the refund status, amount and currency
  are taken from the signed notification after checking the payment currency, the paid transaction and the amount of
  the requested refund.
- The capture payment request is completed when the notification or the status check finds its transaction paid
  (verified or not); the status check also completes capture requests left processing for transactions that were
  already paid.
- A transaction paid after the Sylius payment was already completed by another transaction, failed or cancelled is
  logged as `critical` and recorded as a warning in the payment details.
- Cancelling a payment in Sylius closes its transactions: a later payment of them is never verified.
- Cancelling a payment in Sylius after a Przelewy24 notification changed its state keeps the state written by the
  notification: the cancellation fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API) and saves
  nothing. `sylius:cancel-unpaid-orders` stops on this exception; orders of its batch cancelled before the conflict may
  already be saved, the others are not, and the next run finishes them; a paid payment protects its order from that
  run.
- A refund in Sylius of a payment already fully refunded in the Przelewy24 panel does not call Przelewy24: it completes
  as covered by the panel refunds or, when the notification of that refund arrives during the refund, fails with HTTP
  409; the payment is `refunded` either way.
- The status check (the customer's return from Przelewy24 or the `status` payment request through the API) reads and
  verifies each transaction with the credentials of the Przelewy24 method that registered it; a transaction that
  completes the payment restores that method on the payment and records the `paid_with_previous_payment_method`
  warning. A transaction whose method was deleted is checked with the method of the payment request; a transaction
  whose method is no longer a configured Przelewy24 method is skipped with a warning in the log.
- Support for applications without the Sylius shop, admin panel or Twig Hooks.
- Documented limit: customer email addresses longer than 50 characters cannot pay with Przelewy24 (API limit).
- Support for PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x. Requires `sylius/sylius` 2.2.12+ or 2.3.2+. Use the
  latest 2.2.x or 2.3.x release: releases before 2.2.13 and 2.3.3 lack the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18, releases before 2.2.15 and 2.3.5
  lack the fix for GHSA-rqvj-fxpc-7jc4 of 2026-12-17, and Composer refuses to install them unless its security
  blocking is disabled.
- Conflicts with `api-platform/metadata` 5.1+, which every API Platform 5.1 component requires: API Platform 5.1
  (released 2026-12-19) is not supported yet. With Sylius 2.3.5 the `ApiPlatform\Metadata\UriVariablesFromIriInterface`
  alias of API Platform 5.1 points to the Sylius `IriConverter`, which does not implement that interface, and with
  Sylius 2.3.6 a mix of `api-platform/metadata` 5.1 with `api-platform/symfony` 5.0 makes the alias point to a class
  that does not implement it; in both cases the service container is invalid (`lint:container` fails).
