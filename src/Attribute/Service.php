<?php

namespace Symfony\Bridge\PhpSpec\Attribute;

use Attribute;

/**
 * Hands the parameter the real service from the test container: by its type, or by the id given.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Service
{
    public function __construct(public ?string $id = null) {}
}
