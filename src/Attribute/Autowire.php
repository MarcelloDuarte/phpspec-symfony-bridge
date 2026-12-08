<?php

namespace Symfony\Bridge\PhpSpec\Attribute;

use Attribute;

/**
 * Hands the parameter a spec helper, built for the example with its constructor arguments autowired from the test
 * container. Never for the class a spec describes.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Autowire {}
