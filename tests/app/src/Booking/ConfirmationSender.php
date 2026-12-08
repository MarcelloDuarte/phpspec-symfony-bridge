<?php

namespace App\Booking;

use App\Entity\Booking;

/** Sends the attendee a confirmation of every booking. */
interface ConfirmationSender
{
    public function confirm(Booking $booking): void;
}
