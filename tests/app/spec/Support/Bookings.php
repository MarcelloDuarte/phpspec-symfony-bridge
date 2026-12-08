<?php

namespace Spec\Support;

use App\Booking\ConfirmationSender;
use App\Booking\RecordedConfirmations;
use App\Entity\Event;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PhpSpec\Browser\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A spec helper: a plain class, autowired for each example, never registered in the application.
 */
final readonly class Bookings
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $em,
        private ConfirmationSender $confirmations,
        #[Autowire('%env(CONFIRMATIONS_URL)%')] public string $confirmationsUrl,
    ) {}

    public function book(int $event, int $seats, string $reference): Response
    {
        return post("/events/$event/bookings", ['json' => ['seats' => $seats, 'reference' => $reference]]);
    }

    public function seatsLeft(int $event): ?int
    {
        return $this->em->find(Event::class, $event)?->seatsLeft();
    }

    /**
     * What the kernel now running confirmed: each kernel starts with none.
     *
     * @return list<string>
     */
    public function confirmed(): array
    {
        \assert($this->confirmations instanceof RecordedConfirmations);

        return $this->confirmations->sent();
    }

    public function count(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM booking');
    }
}
