<?php

namespace App\Booking;

use App\Entity\Booking;
use RuntimeException;

final readonly class HttpConfirmationSender implements ConfirmationSender
{
    public function __construct(private string $url) {}

    public function confirm(Booking $booking): void
    {
        // A real sender would POST to $this->url: specs replace it.
        throw new RuntimeException("No network in specs: replace the confirmation sender ($this->url).");
    }
}
