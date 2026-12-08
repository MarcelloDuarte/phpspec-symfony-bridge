<?php

namespace Spec\Support;

use Doctrine\DBAL\Connection;
use PhpSpec\Browser\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A spec helper: a plain class, autowired for each example, never registered in the application.
 */
final readonly class Bookings
{
    public function __construct(
        private Connection $connection,
        #[Autowire('%env(CONFIRMATIONS_URL)%')] public string $confirmationsUrl,
    ) {}

    public function book(int $event, int $seats, string $reference): Response
    {
        return post("/events/$event/bookings", ['json' => ['seats' => $seats, 'reference' => $reference]]);
    }

    public function count(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM booking');
    }
}
