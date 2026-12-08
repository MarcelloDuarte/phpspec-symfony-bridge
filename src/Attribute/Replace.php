<?php

namespace Symfony\Bridge\PhpSpec\Attribute;

use Attribute;

/**
 * Hands the parameter a double that also replaces the service in the container, by its type or the id given, for the rest of the example and across kernel reboots.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Replace
{
    public function __construct(public ?string $id = null) {}
}
