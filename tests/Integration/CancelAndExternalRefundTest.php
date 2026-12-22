<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPrzelewy24Plugin\Integration;

use Doctrine\ORM\OptimisticLockException;
use Refberg\SyliusPrzelewy24Plugin\Api\Model\Refund;
use Refberg\SyliusPrzelewy24Plugin\Api\Model\Transaction;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use function array_filter;
use function array_map;
use function array_values;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class CancelAndExternalRefundTest extends IntegrationTestCase
{
    public function test_transaction_of_a_payment_cancelled_in_sylius_is_never_verified(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $sessionId = $this->p24->lastSessionId();

        $this->applyTransition($payment, PaymentTransitions::TRANSITION_CANCEL);

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertSame(['cancelled_session_ids' => [$sessionId]], $requests[0]->getResponseData());
        self::assertTrue($this->details($payment)->isCancelled($sessionId));

        // The customer pays the old transaction anyway: it is not verified, so Przelewy24 does not settle it.
        $this->p24->pay($sessionId);
        self::assertSame(Response::HTTP_OK, $this->notifyTransaction($sessionId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('cancelled', $payment->getState());
        self::assertSame([['type' => PaymentDetails::WARNING_LATE_PAYMENT, 'session_id' => $sessionId]], PaymentDetails::of($payment)->warnings());
        self::assertSame([], $this->p24->requests('PUT'));
        self::assertSame(Transaction::STATUS_ADVANCE_PAYMENT, $this->p24->transaction($sessionId)['status']);
    }

    public function test_cancel_request_for_a_payment_that_was_not_cancelled_in_sylius_changes_nothing(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $sessionId = $this->p24->lastSessionId();

        $this->dispatchPaymentRequest($payment, PaymentRequestInterface::ACTION_CANCEL);

        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertFalse($this->details($payment)->isCancelled($sessionId));
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        $this->payAndNotify();
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_cancel_in_sylius_racing_a_payment_notification_does_not_overwrite_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $sessionId = $this->p24->lastSessionId();
        $stale = $this->reloadPayment($payment);
        $orderId = $this->p24->pay($sessionId);
        $this->p24->setStatus($sessionId, Transaction::STATUS_PAYMENT_MADE);
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_COMPLETED, $sessionId, $orderId);

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_CANCEL);
            self::fail('The stale cancel transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_COMPLETED, $this->storedState($stale));
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_CANCEL));
        self::assertFalse($this->details($payment)->isCancelled($sessionId));
    }

    public function test_refund_in_sylius_racing_a_panel_refund_notification_does_not_overwrite_the_payment(): void
    {
        $payment = $this->paidPayment();
        $stale = $this->reloadPayment($payment);
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), (int) $stale->getAmount());
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_REFUNDED, panelRefundsUuid: $refundsUuid);

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_REFUND);
            self::fail('The stale refund transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_REFUNDED, $this->storedState($stale));
        self::assertSame([], $this->p24->requests('POST', '#/refund$#'));
        // Only the narrow window is modelled (notification saved after the listener looked for a refund request), so the
        // refund request a real notification completes is not recreated: none may come from the stale transition.
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND));
    }

    public function test_full_refund_made_in_the_przelewy24_panel_marks_the_payment_refunded(): void
    {
        $payment = $this->paidPayment();
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), 1500);

        $body = $this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED);
        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        // Sylius must not ask Przelewy24 for a second refund.
        self::assertSame([], $this->p24->requests('POST', '#/refund$#'));
        $details = $this->details($payment);
        self::assertSame(1500, $details->completedRefundAmount());
        self::assertTrue(self::at($details->refunds(), $refundsUuid, 'external'));
        self::assertFalse($details->hasActiveRefund());
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertTrue(self::at($requests[0]->getResponseData(), 'covered_by_external_refunds'));
    }

    public function test_panel_refund_is_recorded_from_its_sign_when_przelewy24_refuses_to_list_refunds(): void
    {
        $payment = $this->paidPayment();
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), 1500);
        // A pending refund in the API would be retried with HTTP 5xx, so HTTP 200 comes only from the signed notification.
        $this->p24->setRefundApiStatus($refundsUuid, 2);
        $this->p24->failNextRequest(401, 'Incorrect authentication', '#^/api/v1/refund/by/orderId/#');

        self::assertSame(Response::HTTP_OK, $this->notify($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED))->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame(1500, $details->completedRefundAmount());
        self::assertTrue(self::at($details->refunds(), $refundsUuid, 'external'));
    }

    public function test_partial_refund_made_in_the_przelewy24_panel_is_only_recorded(): void
    {
        $payment = $this->paidPayment();
        $sessionId = $this->p24->lastSessionId();
        $refundsUuid = $this->p24->createPanelRefund($sessionId, 500);

        self::assertSame(Response::HTTP_OK, $this->notify($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame(500, $this->details($payment)->completedRefundAmount());
        self::assertSame([], $this->p24->requests('POST', '#/refund$#'));
    }

    public function test_rejected_panel_refund_does_not_change_the_payment(): void
    {
        $payment = $this->paidPayment();
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), 1500);

        self::assertSame(Response::HTTP_OK, $this->notify($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_REJECTED))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame(0, $details->completedRefundAmount());
        self::assertSame(0, $details->activeRefundAmount());
    }

    public function test_refund_notification_in_another_currency_is_ignored(): void
    {
        $payment = $this->paidPayment();
        $sessionId = $this->p24->lastSessionId();
        $refundsUuid = $this->p24->createPanelRefund($sessionId, 1500);
        $this->p24->overrideTransaction($sessionId, 'currency', 'EUR');

        self::assertSame(Response::HTTP_OK, $this->notify($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->details($payment)->refunds());
    }

    public function test_panel_refund_not_listed_by_przelewy24_is_not_recorded(): void
    {
        $payment = $this->paidPayment();
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), 1500);
        $body = json_decode($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $body['requestId'] = 'not-listed';

        self::assertSame(Response::HTTP_OK, $this->notify(json_encode($body, JSON_THROW_ON_ERROR))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->details($payment)->refunds());
        $failed = array_filter($this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY), static fn (PaymentRequestInterface $request): bool => PaymentRequestInterface::STATE_FAILED === $request->getState());
        self::assertSame([['error' => 'The Przelewy24 API does not list this refund for the transaction.']], array_values(array_map(static fn (PaymentRequestInterface $request): array => $request->getResponseData(), $failed)));
    }

    public function test_panel_refund_notification_with_the_request_id_of_another_refund_is_not_recorded(): void
    {
        $payment = $this->paidPayment();
        $sessionId = $this->p24->lastSessionId();
        $first = $this->p24->createPanelRefund($sessionId, 500);
        $second = $this->p24->createPanelRefund($sessionId, 1000);
        $body = json_decode($this->p24->refundNotificationBody($first, Refund::NOTIFICATION_STATUS_COMPLETED), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $body['requestId'] = 'panel-' . $second;

        self::assertSame(Response::HTTP_OK, $this->notify(json_encode($body, JSON_THROW_ON_ERROR))->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
        $failed = array_filter($this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY), static fn (PaymentRequestInterface $request): bool => PaymentRequestInterface::STATE_FAILED === $request->getState());
        self::assertSame([['error' => 'The Przelewy24 API lists this refund with another amount, currency or status.']], array_values(array_map(static fn (PaymentRequestInterface $request): array => $request->getResponseData(), $failed)));
    }

    public function test_panel_refund_above_the_payment_amount_is_ignored(): void
    {
        $payment = $this->paidPayment();
        $refundsUuid = $this->p24->createPanelRefund($this->p24->lastSessionId(), 1501);

        self::assertSame(Response::HTTP_OK, $this->notify($this->p24->refundNotificationBody($refundsUuid, Refund::NOTIFICATION_STATUS_COMPLETED))->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->details($payment)->refunds());
    }

    private function paidPayment(): PaymentInterface
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $this->payAndNotify();
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        return $payment;
    }

    /**
     * Writes the payment the way a concurrent notification would, behind the back of the entity manager.
     */
    private function storeInAnotherProcess(PaymentInterface $stale, string $state, ?string $completedSessionId = null, ?int $orderId = null, ?string $panelRefundsUuid = null): void
    {
        $stored = new Payment();
        $stored->setDetails($stale->getDetails());
        $details = PaymentDetails::of($stored);
        if (null !== $completedSessionId) {
            $details->recordTransaction(new Transaction($completedSessionId, $orderId, Transaction::STATUS_PAYMENT_MADE, (int) $stale->getAmount(), (string) $stale->getCurrencyCode()));
            $details->setCompletedSessionId($completedSessionId);
        }
        if (null !== $panelRefundsUuid) {
            $details->recordExternalRefund($panelRefundsUuid, 'panel-' . $panelRefundsUuid, Refund::STATUS_COMPLETED, (int) $stale->getAmount(), (string) $stale->getCurrencyCode());
        }
        $details->save();

        $this->em()->getConnection()->update(
            $this->em()->getClassMetadata($stale::class)->getTableName(),
            ['state' => $state, 'details' => json_encode($stored->getDetails(), JSON_THROW_ON_ERROR)],
            ['id' => $stale->getId()],
        );
    }

    private function applyStaleTransition(PaymentInterface $stale, string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($stale, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }

    // DBAL, because the entity manager is closed after the failed transaction.
    private function storedState(PaymentInterface $payment): mixed
    {
        return $this->em()->getConnection()->fetchOne(
            'SELECT state FROM ' . $this->em()->getClassMetadata($payment::class)->getTableName() . ' WHERE id = ?',
            [$payment->getId()],
        );
    }

    private function applyTransition(PaymentInterface $payment, string $transition): void
    {
        $payment = $this->reloadPayment($payment);
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        $stateMachine->apply($payment, PaymentTransitions::GRAPH, $transition);
        $this->em()->flush();
    }
}
