<?php

use App\Booking\BookingDesk;
use App\Booking\ConfirmationSender;
use App\Booking\SoldOut;
use App\Entity\Booking;
use App\Entity\Event;
use App\Repository\BookingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\PhpSpec\Attribute\Service;
use Symfony\Bridge\PhpSpec\Autowirer;
use Symfony\Bridge\PhpSpec\ServiceResolver;

use function Symfony\Bridge\PhpSpec\app;

// A unit spec: the class is built with new, every collaborator is a double, and nothing boots a kernel.
describe(BookingDesk::class, function () {
    this('desk', fn (BookingRepository $bookings, EntityManagerInterface $em, ConfirmationSender $confirmations) => new BookingDesk($bookings, $em, $confirmations));

    it('takes the seats, stores the booking and confirms it', function (BookingRepository $bookings, EntityManagerInterface $em, ConfirmationSender $confirmations) {
        $event = new Event('PHP Day', 100);
        allow($bookings->byReference('ref-1'))->toReturn(null);
        expect($em->persist(anInstanceOf(Booking::class)))->toBeCalled();
        expect($em->flush())->toBeCalled();
        expect($confirmations->confirm(anInstanceOf(Booking::class)))->toBeCalled();

        $booking = $this->desk->book($event, 3, 'ref-1');

        expect($booking->seats())->toBe(3);
        expect($event->seatsLeft())->toBe(97);
    });

    it('answers a reference it has seen with the booking already made', function (BookingRepository $bookings) {
        $event = new Event('PHP Day', 100);
        $booked = new Booking($event, 3, 'ref-1');
        allow($bookings->byReference('ref-1'))->toReturn($booked);

        expect($this->desk->book($event, 3, 'ref-1'))->toBe($booked);
        expect($event->seatsLeft())->toBe(100);
    });

    it('refuses more seats than are left', function (BookingRepository $bookings) {
        allow($bookings->byReference('ref-1'))->toReturn(null);

        expect(fn () => $this->desk->book(new Event('PHP Day', 2), 3, 'ref-1'))->toThrow(SoldOut::class, 'PHP Day has 2 seats left, not 3.');
    });

    context('the unit guard', function () {
        it('refuses to boot the kernel', function () {
            expect(fn () => app()->kernel())->toThrow(LogicException::class, 'The kernel was booted from a unit spec. Move this example to a *Integration.spec.php file.');
        });

        it('refuses #[Service], naming the integration suffix', function () {
            $resolver = new ServiceResolver(app(), new Autowirer(app()));

            expect(fn () => $resolver->resolve(new ReflectionParameter(fn (#[Service] BookingRepository $bookings) => null, 0)))
                ->toThrow(LogicException::class, '$bookings asks the container for a service, which a unit spec has none of. Move this example to a *Integration.spec.php file.');
        });
    });
});
