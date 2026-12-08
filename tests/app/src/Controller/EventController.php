<?php

namespace App\Controller;

use App\Booking\BookingDesk;
use App\Booking\SoldOut;
use App\Repository\EventRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final readonly class EventController
{
    public function __construct(private EventRepository $events, private BookingDesk $desk) {}

    #[Route('/events/{id}/bookings', methods: ['POST'])]
    public function book(int $id, Request $request): JsonResponse
    {
        $event = $this->events->find($id);
        if ($event === null) {
            return new JsonResponse(['error' => 'unknown event'], 404);
        }

        $body = $request->toArray();
        try {
            $booking = $this->desk->book($event, (int) $body['seats'], (string) $body['reference']);
        } catch (SoldOut $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }

        return new JsonResponse(['booking' => $booking->id(), 'seatsLeft' => $event->seatsLeft(), 'source' => $request->query->get('source')], 201);
    }

    #[Route('/events/{id}', methods: ['GET'])]
    public function show(int $id, Request $request): JsonResponse
    {
        $event = $this->events->find($id);
        if ($event === null) {
            return new JsonResponse(['error' => 'unknown event'], 404);
        }

        return new JsonResponse(['name' => $event->name(), 'seatsLeft' => $event->seatsLeft(), 'via' => $request->headers->get('X-Via')]);
    }
}
