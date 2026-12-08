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

use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * Committed and transient rows of a container, folded one placed child at a time.
 *
 * The same fold serves a walk over every child and the summary of children whose
 * rows were skipped, so both derive the same regions from the same placements.
 *
 * @experimental
 *
 * @internal
 */
final class RegionSummary
{
    /** Rows above this container-relative row are committed. */
    public int $committed = 0;

    /** @var list<array{int, int}> container-relative rows that only removable rows cover */
    public array $transient = [];

    public bool $previousPlaced = false;
    public bool $lastingSeen = false;

    public function __construct(
        private readonly int $gap,
        private readonly bool $vertical,
    ) {
    }

    /**
     * @param int                   $offset         first row of the child, relative to its container
     * @param list<array{int, int}> $childTransient rows of the child that only removable rows cover
     */
    public function fold(AbstractWidget $child, int $offset, int $rows, int $childCommitted, array $childTransient): void
    {
        if ($child->isFinal() && $rows > 0) {
            $childCommitted = $rows;
        }
        if ($childCommitted > 0) {
            $this->committed = max($this->committed, $offset + $childCommitted);
        }

        // Horizontal siblings can retain the same rows: conservatively
        // keep them lasting unless the container itself is transient.
        if (!$this->vertical) {
            return;
        }

        if ($child->isTransient()) {
            $childTransient = [[0, $rows]];
        } elseif ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
            $childTransient = [];
        }
        $transientChild = 0 === $childCommitted && $rows > 0 && self::countTransientRows($childTransient) === $rows;
        // Removing a transient child also removes one vertical gap.
        // Before the first lasting child, that is the following gap;
        // afterwards it is the gap immediately preceding the child.
        if ($this->gap > 0 && $this->previousPlaced && ($transientChild || !$this->lastingSeen)) {
            $this->transient[] = [max(0, $offset - $this->gap), $offset];
        }
        $this->previousPlaced = true;
        $this->lastingSeen = $this->lastingSeen || !$transientChild;
        foreach ($childTransient as [$first, $last]) {
            if ($last > $first) {
                $this->transient[] = [$offset + $first, $offset + $last];
            }
        }
    }

    /**
     * Rows that only removable content covers, clipped to the container.
     *
     * @return list<array{int, int}>
     */
    public function transientBelow(int $height): array
    {
        $transient = [];
        foreach ($this->transient as [$first, $last]) {
            $first = max(0, $first);
            $last = min($height, $last);
            if ($last > $first) {
                $transient[] = [$first, $last];
            }
        }

        return $transient;
    }

    /**
     * @param list<array{int, int}> $regions
     */
    public static function countTransientRows(array $regions, int $committed = 0): int
    {
        usort($regions, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $count = 0;
        $end = $committed;
        foreach ($regions as [$first, $last]) {
            $count += max(0, $last - max($first, $end));
            $end = max($end, $last);
        }

        return $count;
    }
}
