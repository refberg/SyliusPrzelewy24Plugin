<?php

declare(strict_types=1);

namespace Refberg\SyliusPrzelewy24Plugin\CommandHandler;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24ApiException;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24Exception;
use Refberg\SyliusPrzelewy24Plugin\Api\Exception\Przelewy24TransportException;
use Refberg\SyliusPrzelewy24Plugin\Command\StatusPaymentRequest;
use Refberg\SyliusPrzelewy24Plugin\Config\CredentialsResolverInterface;
use Refberg\SyliusPrzelewy24Plugin\Config\InvalidConfigurationException;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentDetails;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentLockerInterface;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusPrzelewy24Plugin\Payment\PaymentSynchronizerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use function array_slice;

/**
 * Runs when the customer comes back from Przelewy24 (after-pay) or when an API client asks for the status.
 *
 * The state is read from GET /transaction/by/sessionId; query parameters of the return URL are ignored.
 * A paid transaction is verified here as well, so the payment is completed even when no notification arrives.
 *
 * @internal
 */
final readonly class StatusPaymentRequestHandler
{
    use PaymentRequestHandlerTrait;

    /** Only the newest open transactions are checked, so a payment with many attempts stays fast. */
    private const MAX_CHECKED_TRANSACTIONS = 3;

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>|null $paymentMethodRepository
     */
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private CredentialsResolverInterface $credentialsResolver,
        private PaymentSynchronizerInterface $synchronizer,
        private PaymentLockerInterface $paymentLocker,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger = new NullLogger(),
        private ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        private ?PaymentMethodRepositoryInterface $paymentMethodRepository = null,
    ) {
    }

    public function __invoke(StatusPaymentRequest $command): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        $payment = self::corePayment($paymentRequest);
        $paid = null;
        $firstError = null;

        try {
            $method = $paymentRequest->getMethod();
            $credentials = $this->credentialsResolver->resolve($method);
            $this->paymentLocker->lock($payment);

            $details = PaymentDetails::of($payment);
            foreach (array_slice($details->getOpenSessionIds(), 0, self::MAX_CHECKED_TRANSACTIONS) as $sessionId) {
                $transactionMethod = $this->transactionMethod($this->paymentMethodRepository, $details, $sessionId, $method);

                try {
                    $transactionCredentials = $transactionMethod === $method ? $credentials : $this->credentialsResolver->resolve($transactionMethod);
                } catch (InvalidConfigurationException $exception) {
                    $this->logger->warning('Skipped Przelewy24 transaction status check: the payment method that registered the transaction is not usable.', [
                        'payment_id' => $payment->getId(),
                        'session_id' => $sessionId,
                        'reason' => $exception->getMessage(),
                    ]);

                    continue;
                }

                try {
                    if (PaymentStateApplierInterface::RESULT_COMPLETED === $this->synchronizer->synchronize($payment, $sessionId, $transactionCredentials)) {
                        $paid = [$transactionMethod, $sessionId];
                    }
                } catch (Przelewy24Exception $exception) {
                    // Assumption (not confirmed in the sandbox): an unpaid transaction may be reported as not found.
                    if ($exception instanceof Przelewy24ApiException && $exception->isNotFound()) {
                        continue;
                    }

                    $firstError ??= $exception;
                    // Every further timeout would keep the payment locked longer.
                    if ($exception instanceof Przelewy24TransportException) {
                        break;
                    }
                }
            }
            $this->closeCaptureRequests($this->paymentRequestRepository, $payment);
            if ($firstError instanceof Przelewy24Exception) {
                throw $firstError;
            }
        } catch (Przelewy24Exception|InvalidConfigurationException $exception) {
            $this->logger->warning('Could not check Przelewy24 transaction status.', [
                'payment_id' => $payment->getId(),
                'reason' => $exception->getMessage(),
            ]);
            $this->failRequest($paymentRequest, $exception->getMessage());
            if (null !== $paid) {
                $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
            }

            return;
        }

        $details = PaymentDetails::of($payment);
        $currentSessionId = $details->getCurrentSessionId();

        $this->completeRequest($paymentRequest, [
            'payment_state' => $payment->getState(),
            'session_id' => $currentSessionId,
            'p24_status' => null !== $currentSessionId ? $details->getTransactionStatus($currentSessionId) : null,
        ]);
        if (null !== $paid) {
            $this->saveRequestAndRestorePaidMethod($paymentRequest, $payment, ...$paid);
        }
    }

    private function saveRequestAndRestorePaidMethod(PaymentRequestInterface $paymentRequest, PaymentInterface $payment, PaymentMethodInterface $method, string $sessionId): void
    {
        if ($payment->getMethod() !== $method) {
            // On a method change Sylius cancels the requests of other methods that are open in the database, so the finished one is saved first.
            $this->paymentRequestRepository?->add($paymentRequest);
        }
        $this->restorePaidMethod($payment, $method, $sessionId);
    }
}
