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
 * The leading children of a vertical container that lie entirely in the scrollback.
 *
 * The Renderer keeps one per container and extends it as more rows reach the
 * scrollback, reading each child's cached lines once. The children are not
 * rendered again while none of them is invalidated.
 *
 * @experimental
 *
 * @internal
 */
final class SkippedPrefix
{
    public RegionSummary $regions;

    /** Number of children accounted for, hidden and empty ones included. */
    public int $scanned = 0;

    /** Number of children the container had when the prefix was last read. */
    public int $childCount = 0;

    /** Rows the skipped children occupy, the gaps between them included. */
    public int $height = 0;
    public int $placedCount = 0;
    public int $maxVisibleWidth = 0;
    /** Skipped children that are not hidden: the placed ones and those that take no row. The layout spaces them like the others. */
    public int $visibleCount = 0;

    /** @var list<LineBufferInterface> lines of each skipped child, with the gap that precedes it */
    public array $parts = [];

    /**
     * @var list<array{AbstractWidget, int, int, int, list<array{int, int}>}> each skipped child that has rows:
     *                                                                        the child, its first row, its row count, its committed rows and its transient rows
     */
    public array $placed = [];

    public function __construct(
        public readonly int $columns,
        public readonly int $rows,
        public readonly int $top,
        public readonly int $gap,
    ) {
        $this->regions = new RegionSummary($gap, true);
    }

    /**
     * The skipped rows, read from the children's lines only when something asks for them.
     */
    public function lines(): LineBufferInterface
    {
        return new DeferredLineBuffer($this, \count($this->parts), $this->height, $this->maxVisibleWidth);
    }
}
