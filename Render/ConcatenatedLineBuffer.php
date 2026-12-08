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

use Symfony\Component\Tui\Exception\OutOfBoundsException;

/**
 * @experimental
 *
 * @internal
 */
final class ConcatenatedLineBuffer implements LineBufferInterface
{
    /** @var list<LineBufferInterface> */
    private array $buffers;
    /** @var list<int> */
    private array $offsets = [];
    /** @var list<int> */
    private array $counts = [];
    private int $lastBuffer = 0;
    private int $lineCount = 0;
    private int $maxVisibleWidth = 0;

    /**
     * @param iterable<LineBufferInterface> $buffers
     */
    public function __construct(iterable $buffers)
    {
        $this->buffers = [];

        foreach ($buffers as $buffer) {
            if (0 === $bufferCount = \count($buffer)) {
                continue;
            }

            $this->offsets[] = $this->lineCount;
            $this->counts[] = $bufferCount;
            $this->buffers[] = $buffer;
            $this->lineCount += $bufferCount;
            $this->maxVisibleWidth = max($this->maxVisibleWidth, $buffer->getMaxVisibleWidth());
        }
    }

    public function count(): int
    {
        return $this->lineCount;
    }

    public function getLine(int $index): string
    {
        if ($index < 0 || $index >= $this->lineCount) {
            throw new OutOfBoundsException(\sprintf('Line index %d is out of bounds.', $index));
        }

        $i = $this->bufferAt($index);

        return $this->buffers[$i]->getLine($index - $this->offsets[$i]);
    }

    public function slice(int $offset, int $length): array
    {
        if ($offset < 0 || $length < 0) {
            throw new OutOfBoundsException('Line slice offset and length must be non-negative.');
        }
        if (0 === $length || $offset >= $this->lineCount) {
            return [];
        }

        $lines = [];
        $remaining = min($length, $this->lineCount - $offset);

        // The buffer holding the first line is found by bisection: a long list is sliced near its end on every frame.
        $i = $this->bufferAt($offset);
        $offset -= $this->offsets[$i];
        for ($bufferCount = \count($this->buffers); $i < $bufferCount && $remaining > 0; ++$i) {
            $bufferLines = $this->buffers[$i]->slice($offset, min($remaining, $this->counts[$i] - $offset));
            foreach ($bufferLines as $line) {
                $lines[] = $line;
            }
            $remaining -= \count($bufferLines);
            $offset = 0;
        }

        return $lines;
    }

    public function toArray(): array
    {
        return $this->slice(0, $this->lineCount);
    }

    /**
     * The index of the buffer that holds the line, which must be in range.
     */
    private function bufferAt(int $index): int
    {
        $i = $this->lastBuffer;
        if ($index >= $this->offsets[$i] && $index < $this->offsets[$i] + $this->counts[$i]) {
            return $i;
        }

        $low = 0;
        $high = \count($this->offsets) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($this->offsets[$mid] <= $index) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $this->lastBuffer = $low;
    }

    public function getMaxVisibleWidth(): int
    {
        return $this->maxVisibleWidth;
    }

    /**
     * @return list<LineBufferInterface>
     */
    public function getBuffers(): array
    {
        return $this->buffers;
    }

    public function getIterator(): \Traversable
    {
        foreach ($this->buffers as $buffer) {
            foreach ($buffer as $line) {
                yield $line;
            }
        }
    }
}
