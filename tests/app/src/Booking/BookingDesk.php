<?php

namespace App\Booking;

use App\Entity\Booking;
use App\Entity\Event;
use App\Repository\BookingRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class BookingDesk
{
    public function __construct(
        private BookingRepository $bookings,
        private EntityManagerInterface $em,
        private ConfirmationSender $confirmations,
    ) {}

    /**
     * Books the seats once: the same reference again answers the booking already made.
     */
    public function book(Event $event, int $seats, string $reference): Booking
    {
        $booked = $this->bookings->byReference($reference);
        if ($booked !== null) {
            return $booked;
        }

        if ($seats > $event->seatsLeft()) {
            throw new SoldOut(sprintf('%s has %d seats left, not %d.', $event->name(), $event->seatsLeft(), $seats));
        }

        $event->take($seats);
        $booking = new Booking($event, $seats, $reference);
        $this->em->persist($booking);
        $this->em->flush();
        $this->confirmations->confirm($booking);

        return $booking;
    }
}
