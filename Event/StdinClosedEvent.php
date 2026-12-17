<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Event;

/**
 * Dispatched once the terminal has stopped watching STDIN after EOF or a failed read.
 *
 * @experimental
 */
final readonly class StdinClosedEvent
{
    public function __construct(
        public bool $eof,
        public bool $returnedFalse,
        public ?string $error,
    ) {
    }
}
