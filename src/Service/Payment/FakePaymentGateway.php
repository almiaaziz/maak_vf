<?php

namespace App\Service\Payment;

use App\Entity\Order;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Student-project gateway: no real money moves, the caller decides the outcome.
 */
#[AsAlias(PaymentGatewayInterface::class)]
final class FakePaymentGateway implements PaymentGatewayInterface
{
    public function charge(Order $order, bool $simulateSuccess): bool
    {
        return $simulateSuccess;
    }
}