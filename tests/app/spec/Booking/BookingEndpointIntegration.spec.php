<?php

use App\Booking\ConfirmationSender;
use App\Booking\RecordedConfirmations;
use App\Entity\Booking;
use App\Entity\Event;
use App\Repository\BookingRepository;
use Spec\Support\Bookings;
use PhpSpec\Symfony\Attribute\Autowire;
use PhpSpec\Symfony\Attribute\Replace;
use PhpSpec\Symfony\Attribute\Service;

use function PhpSpec\Symfony\{app, id, insert, latest, seed};

describe('POST /events/{id}/bookings', function () {
    seed(fn () => insert(Event::class, ['id' => 7, 'name' => 'PHP Day', 'seatsLeft' => 100]));

    it('books the seats, persists the booking and confirms it', function (#[Replace] ConfirmationSender $confirmations, #[Service] BookingRepository $bookings) {
        expect($confirmations->confirm(anInstanceOf(Booking::class)))->toBeCalled();

        $response = post('/events/7/bookings', ['json' => ['seats' => 3, 'reference' => 'ref-1']]);

        expect($response)->toHaveStatus(201);
        expect($response->json['seatsLeft'])->toBe(97);
        expect($response->json['booking'])->toBe(latest(Booking::class)->id());
        expect($bookings->byReference('ref-1')?->seats())->toBe(3);
    });

    it('starts from the seed again: the booking before was rolled back', function (#[Autowire] Bookings $helper) {
        expect($helper->count())->toBe(0);
        expect(get('/events/7')->json['seatsLeft'])->toBe(100);
    });

    it('refuses more seats than are left', function (#[Autowire] Bookings $helper) {
        expect($helper->book(7, 500, 'ref-2'))->toHaveStatus(409);
    });

    it('autowires a helper with Symfony #[Autowire] arguments', function (#[Autowire] Bookings $helper) {
        expect($helper->confirmationsUrl)->toBe('https://mail.example.com');
    });

    it('adds the query option to the URL of a POST', function () {
        $response = post('/events/7/bookings', ['json' => ['seats' => 1, 'reference' => 'ref-q'], 'query' => ['source' => 'partner']]);

        expect($response->json['source'])->toBe('partner');
    });

    it('takes request options on a GET', function () {
        expect(get('/events/7', ['headers' => ['X-Via' => 'spec']])->json['via'])->toBe('spec');
    });

    it('keeps a replacement across kernel reboots', function (#[Replace] ConfirmationSender $confirmations) {
        expect($confirmations->confirm(anInstanceOf(Booking::class)))->toBeCalled(2);

        post('/events/7/bookings', ['json' => ['seats' => 1, 'reference' => 'ref-3']]);
        $response = post('/events/7/bookings', ['json' => ['seats' => 1, 'reference' => 'ref-4']]);

        expect($response->json['seatsLeft'])->toBe(98);
    });

    it('serves the first request from the kernel a helper already booted', function () {
        $em = app()->em();

        get('/events/7');

        expect(app()->em())->toBe($em);
    });

    it('keeps the services a helper holds on the kernel that answers, across reboots', function (#[Autowire] Bookings $helper) {
        expect($helper->seatsLeft(7))->toBe(100);

        $helper->book(7, 1, 'ref-a');
        $helper->book(7, 2, 'ref-b');

        expect($helper->seatsLeft(7))->toBe(97);
        expect($helper->confirmed())->toBe(['ref-b']);
    });

    it('keeps a #[Service] on the kernel that answers, across reboots', function (#[Service] BookingRepository $bookings, #[Service] ConfirmationSender $sender) {
        post('/events/7/bookings', ['json' => ['seats' => 1, 'reference' => 'ref-c']]);
        post('/events/7/bookings', ['json' => ['seats' => 1, 'reference' => 'ref-d']]);

        expect($bookings->byReference('ref-d')?->seats())->toBe(1);
        expect($sender instanceof RecordedConfirmations ? $sender->sent() : null)->toBe(['ref-d']);
    });

    it('reads ids rather than assuming them', function () {
        expect(id(Event::class, ['name' => 'PHP Day']))->toBe(7);
    });

    context('with a booking already made', function () {
        seed(function (#[Replace] ConfirmationSender $confirmations) {
            allow($confirmations->confirm(cetera()));
            post('/events/7/bookings', ['json' => ['seats' => 40, 'reference' => 'ref-seeded']]);
        });

        it('answers the same reference again without taking seats twice', function (#[Autowire] Bookings $helper) {
            $response = $helper->book(7, 40, 'ref-seeded');

            expect($response)->toHaveStatus(201);
            expect($response->json['seatsLeft'])->toBe(60);
            expect($helper->count())->toBe(1);
        });

        it('sees the outer seed and its own', function () {
            expect(app()->em()->find(Event::class, 7)?->seatsLeft())->toBe(60);
        });
    });

    it('rolls the inner seed back once its context is over', function (#[Autowire] Bookings $helper) {
        expect($helper->count())->toBe(0);
    });
});

describe('a describe without a seed', function () {
    it('starts from an empty database', function (#[Autowire] Bookings $helper) {
        expect(app()->connection()->fetchOne('SELECT COUNT(*) FROM event'))->toBe(0);
        expect($helper->count())->toBe(0);
    });
});
