<?php

namespace App\Entity;

use App\Repository\EventRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventRepository::class)]
class Event
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 50)] private string $name,
        #[ORM\Column] private int $seatsLeft,
    ) {}

    public function id(): ?int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function seatsLeft(): int
    {
        return $this->seatsLeft;
    }

    public function take(int $seats): void
    {
        $this->seatsLeft -= $seats;
    }
}
