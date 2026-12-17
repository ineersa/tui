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

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\DefaultStyleSheet;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * Renders the widget tree with style resolution, layout, and chrome.
 *
 * The Renderer:
 * 1. Resolves styles through cascade (* → FQCN → CSS class → state → instance)
 * 2. Computes layout (vertical/horizontal with gap and fill children)
 * 3. Calls widget->render() with enriched context
 * 4. Applies chrome (padding, border, background) around widget content
 *
 * All widget types are rendered through the Renderer: containers via
 * renderContainer(), and leaf widgets by delegating to widget->render().
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Renderer implements WidgetRendererInterface
{
    private StyleSheet $styleSheet;
    private FontRegistry $fontRegistry;
    private PositionTracker $positionTracker;
    private LayoutEngine $layoutEngine;
    private ChromeApplier $chromeApplier;

    /** @var array<class-string, bool> */
    private array $postRenderOverridden = [];
    /** @var array<class-string, bool> whether the container class lists its children itself, in all() */
    private array $listsItsChildren = [];

    /** Current terminal columns, set during render() for breakpoint resolution */
    private ?int $currentColumns = null;

    /**
     * Resolved styles for the current frame, keyed on the widget's render
     * revision so that a style changed from beforeRender() is picked up.
     *
     * @var \WeakMap<AbstractWidget, array{int, Style}>
     */
    private \WeakMap $styleCache;

    /**
     * Subtree regions in widget-relative rows, cached alongside the rendered lines.
     * Moving a cached subtree only changes its placement, not these offsets.
     *
     * @var \WeakMap<AbstractWidget, array{\WeakReference<LineBufferInterface>, int, list<array{int, int}>}>
     */
    private \WeakMap $regionCache;
    /** @var \WeakMap<ContainerWidget, SkippedPrefix> */
    private \WeakMap $skippedPrefixes;
    private int $committedLineCount = 0;
    private int $transientRowCount = 0;
    /** First row of the current frame that is not already in the scrollback */
    private int $skipAbove = 0;
    private readonly bool $committedRegions;

    /**
     * @param bool $committedRegions Derive committed and transient regions for ScreenWriter's committed mode
     */
    public function __construct(?StyleSheet $styleSheet = null, ?FontRegistry $fontRegistry = null, bool $committedRegions = false)
    {
        $this->fontRegistry = $fontRegistry ?? new FontRegistry();
        $this->styleCache = new \WeakMap();
        $this->regionCache = new \WeakMap();
        $this->skippedPrefixes = new \WeakMap();
        $this->committedRegions = $committedRegions;
        $this->positionTracker = new PositionTracker($committedRegions);
        $this->layoutEngine = new LayoutEngine($this, $this->positionTracker, $this->fontRegistry);
        $this->chromeApplier = new ChromeApplier($this);

        if (null !== $styleSheet) {
            // Clone the user stylesheet to preserve its runtime type
            // (e.g. TailwindStylesheet) so that its resolve() override
            // is used. Merge the defaults underneath: default rules are
            // added only for selectors the user hasn't already defined.
            $this->styleSheet = clone $styleSheet;
            $this->styleSheet->mergeDefaults(DefaultStyleSheet::create());
        } else {
            $this->styleSheet = DefaultStyleSheet::create();
        }
    }

    /**
     * Add a stylesheet.
     */
    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->styleSheet->merge($styleSheet);
    }

    /**
     * Get the stylesheet.
     */
    public function getStyleSheet(): StyleSheet
    {
        return $this->styleSheet;
    }

    /**
     * Get the tracked position of a widget from the last render pass.
     *
     * Returns null if the widget was not rendered or is not being tracked.
     */
    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        return $this->positionTracker->getWidgetRect($widget);
    }

    /**
     * Forget the position of a widget and of its descendants, as they left the widget tree.
     */
    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->positionTracker->removeWidgetRect($widget);
    }

    /**
     * Render the widget tree starting from root.
     *
     * Rows above $skipAbove already reached the scrollback: in committed mode their
     * widgets are not visited again until a replay needs them rendered.
     */
    public function renderFrame(ContainerWidget $root, int $columns, int $rows, int $skipAbove = 0): LineBufferInterface
    {
        $context = new RenderContext($columns, $rows, null, $this->fontRegistry, fillRows: true);
        $this->currentColumns = $columns;
        $this->styleCache = new \WeakMap();
        $this->positionTracker->reset();
        $this->skipAbove = $this->committedRegions ? max(0, $skipAbove) : 0;

        try {
            $result = $this->renderWidgetLines($root, $context);
        } finally {
            $this->skipAbove = 0;
        }

        $this->positionTracker->setWidgetRect($root, new WidgetRect(0, 0, $columns, \count($result)));

        if ($this->committedRegions) {
            [, $this->committedLineCount, $transient] = $this->regionCache[$root];
            $this->transientRowCount = RegionSummary::countTransientRows($transient, $this->committedLineCount);
        }

        return $result;
    }

    public function getCommittedLineCount(): int
    {
        return $this->committedLineCount;
    }

    public function getTransientRowCount(): int
    {
        return $this->transientRowCount;
    }

    public function isCommittedRegionsEnabled(): bool
    {
        return $this->committedRegions;
    }

    public function renderWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        $widget->beforeRender();

        $cacheColumns = $context->getColumns();
        $cacheRows = $context->getRows();
        $cached = $widget->getRenderCache($cacheColumns, $cacheRows);
        if (null !== $cached && (!$this->committedRegions || $cached === ($this->regionCache[$widget][0] ?? null)?->get())) {
            return $cached;
        }

        $resolvedStyle = $this->resolveStyle($widget);

        if ($resolvedStyle->getHidden()) {
            $lines = new ArrayLineBuffer([]);
            $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
            if ($this->committedRegions) {
                $this->regionCache[$widget] = [\WeakReference::create($lines), 0, []];
            }

            return $lines;
        }

        $maxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $maxColumns && $context->getColumns() > $maxColumns) {
            $context = $context->withColumns($maxColumns);
        }

        $styledContext = $context->withStyle($resolvedStyle);

        // Reflection once per class: the hook costs nothing to widgets that
        // do not override it, since only then do the lines need materializing
        $postRenderOverridden = $this->postRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'postRender')->getDeclaringClass()->name;
        $prefix = null;
        $childrenChanged = false;
        if ($widget instanceof ContainerWidget) {
            $childrenVersion = $widget->getChildrenVersion();
            [$lines, $prefix] = $this->renderContainer($widget, $styledContext, $resolvedStyle);
            if (null !== $prefix && $widget->getChildrenVersion() !== $childrenVersion) {
                // A hook changed the children while they were laid out: one may have gone and another have come, so
                // their number alone does not tell. The frame keeps the children it started with, as any layout does;
                // the prefix is dropped, since its indices no longer name the skipped children.
                unset($this->skippedPrefixes[$widget]);
                $childrenChanged = true;
            }
        } else {
            $innerContext = $this->chromeApplier->computeInnerContext($styledContext, $resolvedStyle);
            $lines = $this->chromeApplier->apply(new ArrayLineBuffer(array_values($widget->render($innerContext))), $context->getColumns(), $resolvedStyle, $widget);
        }

        if ($postRenderOverridden) {
            $lines = new ArrayLineBuffer($widget->postRender($lines->toArray(), $context));
        }

        $this->validateLines($widget, $lines, $context->getColumns());
        $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
        $this->positionTracker->markRendered($widget);
        if ($this->committedRegions) {
            $this->cacheRegions($widget, $lines, $prefix, $childrenChanged);
        }

        return $lines;
    }

    private function cacheRegions(AbstractWidget $widget, LineBufferInterface $lines, ?SkippedPrefix $prefix, bool $childrenChanged = false): void
    {
        $height = \count($lines);
        $committed = 0;
        $transient = [];
        // Only container layout supplies placement. Composites and postRender()
        // can move or clip descendants without updating their rectangles.
        if ($widget instanceof ContainerWidget && !$this->postRenderOverridden[$widget::class] && $this->positionTracker->isActive()) {
            [$origin] = $this->positionTracker->currentOffset();
            $style = $this->resolveStyle($widget);
            $vertical = Direction::Vertical === ($style->getDirection() ?? Direction::Vertical);
            $gap = $style->getGap() ?? 0;
            // A container may key the children it lists: what counts here is their position.
            $children = array_values($widget->all());
            if (null !== $prefix && $childrenChanged) {
                // A hook changed the children while they were laid out: the skipped ones are then known by object only.
                $regions = new RegionSummary($gap, $vertical);
                $skipped = 0;
                $listed = [];
                foreach ($children as $child) {
                    $listed[spl_object_id($child)] = true;
                }
                $folded = [];
                foreach ($prefix->placed as [$child, $offset, $childRows, $childCommitted, $childTransient]) {
                    if (isset($listed[spl_object_id($child)])) {
                        $regions->fold($child, $offset, $childRows, $childCommitted, $childTransient);
                        $folded[spl_object_id($child)] = true;
                    }
                }
                $children = array_values(array_filter($children, static fn (AbstractWidget $child): bool => !isset($folded[spl_object_id($child)])));
            } elseif (null !== $prefix) {
                // Children skipped above the scrollback keep the placement and the regions of their last walk.
                $regions = clone $prefix->regions;
                $skipped = $prefix->scanned;
            } else {
                $regions = new RegionSummary($gap, $vertical);
                $skipped = 0;
            }
            for ($index = $skipped, $count = \count($children); $index < $count; ++$index) {
                $child = $children[$index];
                if (!$this->positionTracker->wasPlaced($child) || null === $rect = $this->positionTracker->getWidgetRect($child)) {
                    continue;
                }
                [, $childCommitted, $childTransient] = $this->regionCache[$child] ?? [null, 0, []];
                $regions->fold($child, $rect->row - $origin, $rect->rows, $childCommitted, $childTransient);
            }
            $committed = min($height, $regions->committed);
            $transient = $regions->transientBelow($height);
        }
        $this->regionCache[$widget] = [\WeakReference::create($lines), $widget->isFinal() ? $height : $committed, $widget->isTransient() ? [[0, $height]] : $transient];
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        $revision = $widget->getRenderRevision();
        $cached = $this->styleCache[$widget] ?? null;

        if (null !== $cached && $cached[0] === $revision) {
            return $cached[1];
        }

        $this->styleCache[$widget] = [$revision, $style = $this->styleSheet->resolve($widget, $this->currentColumns)];

        return $style;
    }

    public function measureIntrinsicWidth(AbstractWidget $widget, int $maxColumns, int $rows): int
    {
        $resolvedStyle = $this->resolveStyle($widget);

        // Apply maxColumns from the widget's own style
        $styleMaxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $styleMaxColumns) {
            $maxColumns = min($maxColumns, $styleMaxColumns);
        }

        // Compute chrome (border + padding)
        [$innerColumns] = $this->chromeApplier->computeInnerDimensions($maxColumns, $rows, $resolvedStyle);

        if ($widget instanceof ContainerWidget) {
            // For containers, render children within inner dimensions and measure
            $children = array_values(array_filter(
                $widget->all(),
                fn (AbstractWidget $child) => !$this->resolveStyle($child)->getHidden(),
            ));

            $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
            $gap = $resolvedStyle->getGap() ?? 0;

            if (Direction::Horizontal === $direction) {
                // Horizontal container: sum of children's intrinsic widths + gaps
                $totalWidth = $gap * max(0, \count($children) - 1);
                foreach ($children as $child) {
                    $totalWidth += $this->measureIntrinsicWidth($child, $innerColumns, $rows);
                }
                $contentWidth = $totalWidth;
            } else {
                // Vertical container: widest child
                $contentWidth = 0;
                foreach ($children as $child) {
                    $contentWidth = max($contentWidth, $this->measureIntrinsicWidth($child, $innerColumns, $rows));
                }
            }
        } else {
            // For leaf widgets, render content at inner dimensions and measure widest line
            $innerContext = $this->chromeApplier->computeInnerContext(
                new RenderContext($maxColumns, $rows, null, $this->fontRegistry)->withStyle($resolvedStyle),
                $resolvedStyle,
            );
            $widget->beforeRender();
            $contentLines = $widget->render($innerContext);
            $widget->clearRenderCache();

            $contentWidth = 0;
            foreach ($contentLines as $line) {
                $contentWidth = max($contentWidth, AnsiUtils::visibleWidth($line));
            }
        }

        $chromeWidth = $maxColumns - $innerColumns;

        return min(max(1, $contentWidth + $chromeWidth), $maxColumns);
    }

    /**
     * Render a container widget with its children.
     *
     * @return array{LineBufferInterface, ?SkippedPrefix} the lines, and the children skipped in the scrollback
     */
    private function renderContainer(ContainerWidget $widget, RenderContext $context, Style $resolvedStyle, bool $skip = true): array
    {
        $columns = $context->getColumns();
        $rows = $context->getRows();
        $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
        $gap = $resolvedStyle->getGap() ?? 0;
        $verticalAlign = $resolvedStyle->getVerticalAlign();
        $align = $resolvedStyle->getAlign();

        // Rows in the scrollback keep the placement of their last walk. Only a plain vertical
        // list allows that: chrome, alignment and postRender() read every row, and the height
        // of a filling child depends on all of its siblings. A container that lists its children
        // itself may key, filter or order them otherwise than add() does, so the positions the
        // skip keeps an eye on would not be theirs: it is always walked in full.
        $listsItsChildren = $this->listsItsChildren[$widget::class] ??= ContainerWidget::class !== new \ReflectionMethod($widget, 'all')->getDeclaringClass()->name;
        $prefix = $skip && $this->skipAbove > 0 && Direction::Vertical === $direction && null === $verticalAlign
            && (null === $align || Align::Left === $align) && !$this->postRenderOverridden[$widget::class]
            && !$listsItsChildren && $this->chromeApplier->isIdentity($resolvedStyle)
            ? $this->skipScrollbackRows($widget, $columns, $rows, $gap) : null;
        if (null === $prefix) {
            // Every child is walked: whatever changed since the last walk is seen now, and the rows
            // captured by an earlier skip may not be the ones the walk just placed.
            unset($this->skippedPrefixes[$widget]);
            $widget->takeLowestInvalidatedChild();
        }

        $candidates = null === $prefix ? $widget->all() : \array_slice($widget->all(), $prefix->scanned);
        $children = [];
        foreach ($candidates as $child) {
            if (!$this->resolveStyle($child)->getHidden()) {
                $children[] = $child;
            } elseif ($this->positionTracker->isActive()) {
                $this->positionTracker->removeWidgetRect($child);
            }
        }

        if (!$children && null === $prefix) {
            return [$this->chromeApplier->apply(new ArrayLineBuffer([]), $columns, $resolvedStyle, $widget), null];
        }

        [$innerColumns, $innerRows] = $this->chromeApplier->computeInnerDimensions($columns, $rows, $resolvedStyle);

        $gapLine = null;
        if ($gap > 0) {
            $gapContent = str_repeat(' ', max(1, $innerColumns));
            $gapLine = $resolvedStyle->isPlain() ? $gapContent : $resolvedStyle->apply($gapContent);
        }

        if ($this->positionTracker->isActive()) {
            [$parentRow, $parentCol] = $this->positionTracker->currentOffset();
            [$chromeTop, $chromeLeft] = $this->chromeApplier->computeChromeOffset($resolvedStyle);
            $this->positionTracker->push($parentRow + $chromeTop, $parentCol + $chromeLeft);
        }

        $hasAlign = null !== $align && Align::Left !== $align;
        $hasVerticalAlign = null !== $verticalAlign;

        $childLines = $this->layoutEngine->layout(
            $children,
            $innerColumns,
            $innerRows,
            $gap,
            $direction,
            $gapLine,
            Direction::Horizontal === $direction ? $verticalAlign : null,
            $prefix,
        );

        $this->positionTracker->pop();

        if ($hasVerticalAlign && \count($childLines) < $innerRows
            && ($context->shouldFillRows() || $widget->isVerticallyExpanded())
        ) {
            if (0 < $verticalOffset = $this->layoutEngine->computeVerticalAlignOffset(\count($childLines), $innerRows, $verticalAlign)) {
                $childLines = new ConcatenatedLineBuffer([
                    new ArrayLineBuffer(array_fill(0, $verticalOffset, '')),
                    $childLines,
                ]);
                $this->positionTracker->shiftContentPositions($children, 0, $verticalOffset);
            }
        }

        $shouldPad = ($widget->isVerticallyExpanded() && !$context->shouldFillRows())
            || ($context->shouldFillRows() && $hasVerticalAlign);
        if ($shouldPad && \count($childLines) < $innerRows) {
            $childLines = new ConcatenatedLineBuffer([
                $childLines,
                new ArrayLineBuffer(array_fill(0, $innerRows - \count($childLines), '')),
            ]);
        }

        if ($hasAlign && 0 < $alignOffset = $this->layoutEngine->computeAlignOffset($childLines, $innerColumns, $align)) {
            $childLines = $this->layoutEngine->shiftLines($childLines, $alignOffset);
            $this->positionTracker->shiftContentPositions($children, $alignOffset);
        }

        return [$this->chromeApplier->apply($childLines, $columns, $resolvedStyle, $widget), $prefix];
    }

    /**
     * The leading children of the container that lie entirely in the scrollback.
     *
     * None of them was invalidated since the container last walked its children, so the lines,
     * the placement and the regions of that walk still hold. A pass without position tracking
     * does not know where the container will be placed and goes by its last placement; the
     * tracked pass that follows lays the container out again from the row it is placed at.
     */
    private function skipScrollbackRows(ContainerWidget $widget, int $columns, int $rows, int $gap): ?SkippedPrefix
    {
        $tracker = $this->positionTracker;
        $top = $tracker->isActive() ? $tracker->currentOffset()[0] : ($tracker->getWidgetRect($widget)?->row ?? -1);
        if ($top < 0) {
            return null;
        }
        $skip = $this->skipAbove - $top;
        if ($skip <= 0) {
            return null;
        }

        $lowest = $widget->takeLowestInvalidatedChild();
        $prefix = $this->skippedPrefixes[$widget] ?? null;
        if (null !== $prefix && ($prefix->columns !== $columns || $prefix->rows !== $rows || $prefix->top !== $top || $prefix->gap !== $gap || $prefix->scanned > $lowest)) {
            // The container moved or was restyled, or one of the skipped children changed: walk them again before skipping any.
            unset($this->skippedPrefixes[$widget]);
            $prefix = null;
        }
        $prefix ??= new SkippedPrefix($columns, $rows, $top, $gap);

        $children = $widget->all();
        $prefix->childCount = \count($children);
        while ($prefix->scanned < $lowest && $prefix->scanned < $prefix->childCount) {
            $child = $children[$prefix->scanned];
            if ($this->resolveStyle($child)->getHidden()) {
                ++$prefix->scanned;
                continue;
            }
            if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                break;
            }
            $lines = $child->getRenderCache($columns, $rows);
            if (null === $lines || $lines !== ($this->regionCache[$child][0] ?? null)?->get()) {
                break;
            }
            if ($child instanceof ParentInterface && $tracker->isUntracked($child)) {
                // Rendered by a pass without placement: only the pass that follows finds where its children lie.
                break;
            }
            $height = \count($lines);
            $offset = $prefix->height + ($prefix->placedCount > 0 ? $gap : 0);
            if (0 === $height) {
                // Never placed: it takes no row, but it is one of the children the layout spaces.
                ++$prefix->scanned;
                ++$prefix->visibleCount;
                continue;
            }
            $rect = $tracker->getWidgetRect($child);
            if (null === $rect || $rect->row !== $top + $offset || $rect->rows !== $height) {
                break;
            }
            if ($offset + $height > $skip) {
                break;
            }
            [, $childCommitted, $childTransient] = $this->regionCache[$child];
            $prefix->regions->fold($child, $offset, $height, $childCommitted, $childTransient);
            $prefix->placed[] = [$child, $offset, $height, $childCommitted, $childTransient];
            if ($prefix->placedCount > 0 && $gap > 0) {
                // As wide as a laid out gap, so that an aligned ancestor leaves these rows alone too.
                $prefix->parts[] = new ArrayLineBuffer(array_fill(0, $gap, str_repeat(' ', $gapWidth = max(1, $columns))));
                $prefix->maxVisibleWidth = max($prefix->maxVisibleWidth, $gapWidth);
            }
            $prefix->parts[] = $lines;
            ++$prefix->placedCount;
            ++$prefix->visibleCount;
            $prefix->height = $offset + $height;
            $prefix->maxVisibleWidth = max($prefix->maxVisibleWidth, $lines->getMaxVisibleWidth());
            ++$prefix->scanned;
        }

        if (0 === $prefix->placedCount) {
            unset($this->skippedPrefixes[$widget]);

            return null;
        }
        $this->skippedPrefixes[$widget] = $prefix;

        return $prefix;
    }

    private function validateLines(AbstractWidget $widget, LineBufferInterface $lines, int $availableColumns): void
    {
        if ($lines->getMaxVisibleWidth() <= $availableColumns) {
            return;
        }

        foreach ($lines as $i => $line) {
            if ('' === $line || AnsiUtils::containsImage($line)) {
                continue;
            }

            $lineWidth = AnsiUtils::visibleWidth($line);
            if ($lineWidth > $availableColumns) {
                throw new RenderException(\sprintf("Widget \"%s\" rendered line %d with width %d, exceeding the available %d columns.\nLine preview: \"%s\".", $widget::class, $i, $lineWidth, $availableColumns, mb_substr(AnsiUtils::stripAnsiCodes($line), 0, 100)), $i, $lineWidth, $availableColumns);
            }
        }
    }
}
