<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusPrzelewy24Plugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24ApiException;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24Exception;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24TransportException;
use Refberg\SyliusPrzelewy24Plugin\Api\Model\Transaction;
use Refberg\SyliusPrzelewy24Plugin\Command\StatusPaymentRequest;
use Refberg\SyliusPrzelewy24Plugin\CommandHandler\StatusPaymentRequestHandler;
use Refberg\SyliusPrzelewy24Plugin\Config\CredentialsResolver;
use Refberg\SyliusPrzelewy24Plugin\Config\Przelewy24Credentials;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentDetails;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentStateApplier;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusPrzelewy24Plugin\Przelewy24Gateway;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusPrzelewy24Plugin\Support\FakePrzelewy24;
use Tests\Refberg\SyliusPrzelewy24Plugin\Support\MemoryLogger;
use Tests\Refberg\SyliusPrzelewy24Plugin\Support\PaymentStateMachine;
use function array_filter;
use function array_values;
use function in_array;

final class StatusPaymentRequestHandlerTest extends TestCase
{
    /** @var list<array{string, string|null}> request state and payment method code at each save */
    private array $saved = [];

    #[TestWith([Transaction::STATUS_PAYMENT_MADE, PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith([Transaction::STATUS_ADVANCE_PAYMENT, PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith([Transaction::STATUS_NO_PAYMENT, PaymentRequestInterface::STATE_PROCESSING])]
    public function test_capture_request_of_the_checked_transaction_is_completed_once_it_is_paid(int $p24Status, string $expectedState): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2']);

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-1');
        $otherCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-2');
        $cancelledCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_CANCELLED, 's-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $requests = [$capture, $otherCapture, $cancelledCapture, $statusRequest];

        $this->handle($statusRequest, $requests, ['s-1' => $p24Status, 's-2' => Transaction::STATUS_NO_PAYMENT]);

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(['redirect_url' => 'https://sandbox.przelewy24.pl/trnRequest/token-s-1', 'session_id' => 's-1'], $capture->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_CANCELLED, $cancelledCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([Transaction::STATUS_PAYMENT_MADE])]
    #[TestWith([Transaction::STATUS_PAYMENT_RETURNED])]
    public function test_capture_request_left_processing_for_an_already_paid_transaction_is_completed(int $p24Status): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1']);
        $details = PaymentDetails::of($payment);
        $details->recordTransaction(new Transaction('s-1', 1001, $p24Status, 1500, 'PLN'));
        $details->save();

        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);

        $this->handle($statusRequest, [$capture, $statusRequest], []);

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_not_found_transaction_is_skipped_and_the_next_one_checked(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId) use (&$checked): string {
            $checked[] = $sessionId;
            if ('s-2' === $sessionId) {
                throw new Przelewy24ApiException('Transaction not found (HTTP 404).', 404);
            }
            $details = PaymentDetails::of($synchronized);
            $details->recordTransaction(new Transaction($sessionId, 1001, Transaction::STATUS_PAYMENT_MADE, 1500, 'PLN'));
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, [$capture, $statusRequest], $synchronizer);

        self::assertSame(['s-2', 's-1'], $checked);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_other_api_error_fails_the_request(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1']);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-1');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new Przelewy24ApiException('Verifying transaction failed (HTTP 503).', 503));
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$capture, $statusRequest], $synchronizer, $logger);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Verifying transaction failed (HTTP 503).'], $statusRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $capture->getState());
        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertSame(['payment_id' => 42, 'reason' => 'Verifying transaction failed (HTTP 503).'], $logger->records[0]['context']);
    }

    public function test_older_paid_transaction_completes_the_payment_when_reading_the_newest_one_fails(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $capture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-1');
        $newestCapture = self::request($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, PaymentRequestInterface::STATE_PROCESSING, 's-2');
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (Payment $synchronized, string $sessionId): string => 's-2' === $sessionId
            ? throw new Przelewy24ApiException('failed', 503)
            : (new PaymentStateApplier(new PaymentStateMachine()))->apply($synchronized, new Transaction($sessionId, 1001, Transaction::STATUS_PAYMENT_MADE, 1500, 'PLN')));

        $this->invoke($statusRequest, [$capture, $newestCapture, $statusRequest], $synchronizer);

        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertSame('s-1', PaymentDetails::of($payment)->getCompletedSessionId());
        self::assertSame($method, $payment->getMethod());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $capture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $newestCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'failed'], $statusRequest->getResponseData());
    }

    /**
     * @param list<string> $expectedChecks
     */
    #[TestWith([new Przelewy24ApiException('s-3 failed', 503), ['s-3', 's-2', 's-1'], 's-3 failed'])]
    #[TestWith([new Przelewy24ApiException('s-3 not found', 404), ['s-3', 's-2', 's-1'], 's-2 failed'])]
    #[TestWith([new Przelewy24TransportException('unreachable'), ['s-3'], 'unreachable'])]
    public function test_only_an_unreachable_przelewy24_stops_the_check_and_the_first_error_is_reported(Przelewy24Exception $exception, array $expectedChecks, string $expectedReason): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2', 's-3']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId) use (&$checked, $exception): string {
            $checked[] = $sessionId;

            throw 's-3' === $sessionId ? $exception : new Przelewy24ApiException($sessionId . ' failed', 500);
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger);

        self::assertSame($expectedChecks, $checked);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => $expectedReason], $statusRequest->getResponseData());
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Could not check Przelewy24 transaction status.',
            'context' => ['payment_id' => 42, 'reason' => $expectedReason],
        ]], $logger->records);
        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
    }

    public function test_paid_method_is_restored_when_reading_an_older_transaction_fails(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static fn (PaymentInterface $synchronized, string $sessionId): string => 's-2' === $sessionId
            ? PaymentStateApplierInterface::RESULT_COMPLETED
            : throw new Przelewy24ApiException('Verifying transaction failed (HTTP 503).', 503));

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame($method, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_FAILED, 'BANK_TRANSFER']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'session_id' => 's-2']], PaymentDetails::of($payment)->warnings());
    }

    public function test_paid_transaction_of_the_current_method_does_not_save_the_request(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturn(PaymentStateApplierInterface::RESULT_COMPLETED);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame([], $this->saved);
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    public function test_three_newest_open_transactions_are_checked_and_only_a_completed_one_restores_the_paid_method(): void
    {
        $method = self::p24Method();
        $payment = self::payment($method, ['s-1', 's-2', 's-3', 's-4']);
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId) use (&$checked): string {
            $checked[] = $sessionId;
            $details = PaymentDetails::of($synchronized);
            $details->recordTransaction(new Transaction($sessionId, 1001, Transaction::STATUS_NO_PAYMENT, 1500, 'PLN'));
            $details->save();

            return 's-3' === $sessionId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $locker = $this->createMock(PaymentLockerInterface::class);
        $locker->expects(self::once())->method('lock')->with($payment);

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, locker: $locker);

        self::assertSame(['s-4', 's-3', 's-2'], $checked);
        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'session_id' => 's-3']], PaymentDetails::of($payment)->warnings());
        self::assertSame(['payment_state' => PaymentInterface::STATE_NEW, 'session_id' => 's-4', 'p24_status' => Transaction::STATUS_NO_PAYMENT], $statusRequest->getResponseData());
    }

    public function test_invalid_configuration_fails_the_request(): void
    {
        $method = new PaymentMethod();
        $method->setCode('BANK_TRANSFER');
        $payment = self::payment(self::p24Method(), ['s-1']);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $synchronizer = $this->createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');

        $this->invoke($statusRequest, [$statusRequest], $synchronizer);

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $statusRequest->getState());
        self::assertSame(['error' => 'Payment method "BANK_TRANSFER" is not a Przelewy24 payment method.'], $statusRequest->getResponseData());
    }

    public function test_each_open_transaction_is_checked_with_the_method_that_registered_it_and_that_method_is_restored(): void
    {
        $paidMethod = self::p24Method();
        $method = self::p24Method('P24_OTHER', 654321);
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('s-1', 'token-s-1', 1500, 'PLN', 'P24');
        $details->addTransaction('s-2', 'token-s-2', 1500, 'PLN', 'P24_OTHER');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->expects(self::once())->method('findOneBy')->with(['code' => 'P24'])->willReturn($paidMethod);
        $checkedWithMerchantIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId, Przelewy24Credentials $credentials) use (&$checkedWithMerchantIds): string {
            $checkedWithMerchantIds[$sessionId] = $credentials->merchantId;

            return 's-1' === $sessionId ? PaymentStateApplierInterface::RESULT_COMPLETED : PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['s-2' => 654321, 's-1' => FakePrzelewy24::MERCHANT_ID], $checkedWithMerchantIds);
        self::assertSame($paidMethod, $payment->getMethod());
        self::assertSame([[PaymentRequestInterface::STATE_COMPLETED, 'P24_OTHER']], $this->saved);
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'session_id' => 's-1']], PaymentDetails::of($payment)->warnings());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
    }

    #[TestWith([null, true])]
    #[TestWith(['P24', false])]
    #[TestWith(['UNKNOWN', true])]
    public function test_transaction_without_a_known_registering_method_is_checked_with_the_request_method(?string $methodCode, bool $withRepository): void
    {
        $method = self::p24Method('P24_OTHER', 654321);
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('s-1', 'token-s-1', 1500, 'PLN', $methodCode);
        $details->save();
        $otherMethod = new PaymentMethod();
        $otherMethod->setCode('BANK_TRANSFER');
        $payment->setMethod($otherMethod);
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = null;
        if ($withRepository) {
            $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
            $paymentMethodRepository->method('findOneBy')->willReturn(null);
        }
        $checkedWithMerchantIds = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId, Przelewy24Credentials $credentials) use (&$checkedWithMerchantIds): string {
            $checkedWithMerchantIds[$sessionId] = $credentials->merchantId;

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['s-1' => 654321], $checkedWithMerchantIds);
        self::assertSame($method, $payment->getMethod());
    }

    public function test_open_transaction_of_an_unusable_method_is_skipped_and_the_other_transactions_are_checked(): void
    {
        $unusableMethod = self::p24Method();
        $unusableMethod->getGatewayConfig()?->setConfig([Przelewy24Gateway::CONFIG_ENVIRONMENT => 'sandbox']);
        $method = self::p24Method('P24_OTHER', 654321);
        $payment = self::payment($method, []);
        $details = PaymentDetails::of($payment);
        $details->addTransaction('s-1', 'token-s-1', 1500, 'PLN', 'P24_OTHER');
        $details->addTransaction('s-2', 'token-s-2', 1500, 'PLN', 'P24');
        $details->save();
        $statusRequest = self::request($payment, $method, PaymentRequestInterface::ACTION_STATUS, PaymentRequestInterface::STATE_NEW, null);
        $paymentMethodRepository = self::createStub(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneBy')->willReturn($unusableMethod);
        $checked = [];
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId) use (&$checked): string {
            $checked[] = $sessionId;

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $logger = new MemoryLogger();

        $this->invoke($statusRequest, [$statusRequest], $synchronizer, $logger, paymentMethodRepository: $paymentMethodRepository);

        self::assertSame(['s-1'], $checked);
        self::assertSame([[
            'level' => 'warning',
            'message' => 'Skipped Przelewy24 transaction status check: the payment method that registered the transaction is not usable.',
            'context' => ['payment_id' => 42, 'session_id' => 's-2', 'reason' => 'Payment method "P24" has no valid Przelewy24 "merchant_id" setting.'],
        ]], $logger->records);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $statusRequest->getState());
        self::assertSame($method, $payment->getMethod());
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     * @param array<string, int> $p24Statuses
     */
    private function handle(PaymentRequestInterface $statusRequest, array $requests, array $p24Statuses): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $synchronized, string $sessionId) use ($p24Statuses): string {
            $details = PaymentDetails::of($synchronized);
            $details->recordTransaction(new Transaction($sessionId, 1001, $p24Statuses[$sessionId] ?? Transaction::STATUS_NO_PAYMENT, 1500, 'PLN'));
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });

        $this->invoke($statusRequest, $requests, $synchronizer);
    }

    /**
     * @param list<PaymentRequestInterface> $requests
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    private function invoke(PaymentRequestInterface $statusRequest, array $requests, PaymentSynchronizerInterface $synchronizer, MemoryLogger $logger = new MemoryLogger(), ?PaymentLockerInterface $locker = null, ?PaymentMethodRepositoryInterface $paymentMethodRepository = null): void
    {
        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($statusRequest);

        $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
        $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
            static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
        );
        $paymentRequestRepository->method('add')->willReturnCallback(function (PaymentRequestInterface $request): void {
            $this->saved[] = [$request->getState(), $request->getPayment()->getMethod()?->getCode()];
        });

        $handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            $synchronizer,
            $locker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentRequestRepository,
            $paymentMethodRepository,
        );

        $handler(new StatusPaymentRequest('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
    }

    private static function p24Method(string $code = 'P24', int $merchantId = FakePrzelewy24::MERCHANT_ID): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(Przelewy24Gateway::FACTORY_NAME);
        $gatewayConfig->setConfig([
            Przelewy24Gateway::CONFIG_ENVIRONMENT => 'sandbox',
            Przelewy24Gateway::CONFIG_MERCHANT_ID => (string) $merchantId,
            Przelewy24Gateway::CONFIG_CRC_KEY => FakePrzelewy24::CRC_KEY,
            Przelewy24Gateway::CONFIG_API_KEY => FakePrzelewy24::API_KEY,
        ]);
        $method = new PaymentMethod();
        $method->setCode($code);
        $method->setGatewayConfig($gatewayConfig);

        return $method;
    }

    /**
     * @param list<string> $sessionIds
     */
    private static function payment(PaymentMethod $method, array $sessionIds): Payment
    {
        $payment = new class() extends Payment {
            public function getId(): int
            {
                return 42;
            }
        };
        $payment->setMethod($method);
        $payment->setState(PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        foreach ($sessionIds as $sessionId) {
            $details->addTransaction($sessionId, 'token-' . $sessionId, 1500, 'PLN');
        }
        $details->save();

        return $payment;
    }

    private static function request(PaymentInterface $payment, PaymentMethod $method, string $action, string $state, ?string $sessionId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState($state);
        if (null !== $sessionId) {
            $request->setResponseData(['redirect_url' => 'https://sandbox.przelewy24.pl/trnRequest/token-' . $sessionId, 'session_id' => $sessionId]);
        }

        return $request;
    }
}
