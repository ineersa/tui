<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

/**
 * Rows of a container that the Renderer did not lay out again because they
 * already reached the scrollback.
 *
 * Counting and slicing over them is free of their content: the writer only
 * reads rows below them. A replay or any other reader materializes them from
 * the lines the children rendered before.
 *
 * @experimental
 *
 * @internal
 */
final class DeferredLineBuffer implements LineBufferInterface
{
    private ?LineBufferInterface $lines = null;

    public function __construct(
        private readonly SkippedPrefix $prefix,
        private readonly int $partCount,
        private readonly int $lineCount,
        private readonly int $maxVisibleWidth,
    ) {
    }

    public function count(): int
    {
        return $this->lineCount;
    }

    public function getLine(int $index): string
    {
        return $this->lines()->getLine($index);
    }

    public function slice(int $offset, int $length): array
    {
        return $this->lines()->slice($offset, $length);
    }

    public function toArray(): array
    {
        return $this->lines()->toArray();
    }

    public function getMaxVisibleWidth(): int
    {
        return $this->maxVisibleWidth;
    }

    public function getIterator(): \Traversable
    {
        return $this->lines()->getIterator();
    }

    private function lines(): LineBufferInterface
    {
        // Parts are only appended, so the ones recorded for this frame never change. They are
        // read into one array: a replay walks every row, one call per nested buffer would cost
        // more than the rows themselves.
        return $this->lines ??= new ArrayLineBuffer((new ConcatenatedLineBuffer(\array_slice($this->prefix->parts, 0, $this->partCount)))->toArray());
    }
}
