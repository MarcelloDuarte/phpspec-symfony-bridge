<?php

use App\Entity\Event;
use Doctrine\DBAL\DriverManager;

use function Symfony\Bridge\PhpSpec\{app, insert, isolation};

// What a rolled-back transaction cannot hold: a second connection sees only what was committed.
describe('a second connection', function () {
    isolation('reset');

    beforeEach(fn () => insert(Event::class, ['id' => 1, 'name' => 'Meetup', 'seatsLeft' => 5]));

    it('sees the rows the example committed', function () {
        $second = DriverManager::getConnection(app()->connection()->getParams());

        expect($second->fetchOne('SELECT name FROM event WHERE id = 1'))->toBe('Meetup');
    });

    it('starts each example from rows deleted, its counters left alone', function () {
        expect(app()->connection()->fetchOne('SELECT COUNT(*) FROM event'))->toBe(1);
    });
});
