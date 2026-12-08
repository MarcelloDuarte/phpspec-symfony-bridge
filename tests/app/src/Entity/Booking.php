<?php

namespace App\Entity;

use App\Repository\BookingRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BookingRepository::class)]
class Booking
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)] private Event $event,
        #[ORM\Column] private int $seats,
        #[ORM\Column(length: 64, unique: true)] private string $reference,
    ) {}

    public function id(): ?int
    {
        return $this->id;
    }

    public function event(): Event
    {
        return $this->event;
    }

    public function seats(): int
    {
        return $this->seats;
    }

    public function reference(): string
    {
        return $this->reference;
    }
}
