<?php

namespace App\Service\Payment;

use App\Entity\Order;

interface PaymentGatewayInterface
{
    /** Returns true when the payment is accepted. */
    public function charge(Order $order, bool $simulateSuccess): bool;
}