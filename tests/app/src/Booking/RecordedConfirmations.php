<?php

namespace App\Booking;

use App\Entity\Booking;

/**
 * The test environment's confirmation sender: it records each booking instead of sending it, as an in-memory
 * transport keeps its messages.
 */
final class RecordedConfirmations implements ConfirmationSender
{
    /** @var list<string> the references confirmed */
    private array $sent = [];

    public function confirm(Booking $booking): void
    {
        $this->sent[] = $booking->reference();
    }

    /** @return list<string> */
    public function sent(): array
    {
        return $this->sent;
    }
}
