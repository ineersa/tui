<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget;

use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Render\RenderContext;

/**
 * Container widget that groups child widgets with optional styling.
 *
 * Supports:
 * - Vertical or horizontal layout (via Style::direction)
 * - Gap between children (via Style::gap)
 * - Padding, border, background via Style
 * - Vertically expandable children
 *
 * Layout direction and gap are style properties, configurable via
 * stylesheets or inline styles:
 *
 *     $container->setStyle(new Style(direction: Direction::Horizontal, gap: 1));
 *
 * Or via stylesheet rules:
 *
 *     $stylesheet->addRule('.panes', new Style(direction: Direction::Horizontal, gap: 2));
 *
 * Layout and chrome rendering is handled by the Renderer.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ContainerWidget extends AbstractWidget implements WidgetContainerInterface, VerticallyExpandableInterface
{
    /** @var AbstractWidget[] */
    private array $children = [];
    private bool $verticallyExpanded = false;
    private ?bool $isVerticallyExpandedCache = null;
    private int $isVerticallyExpandedRevision = -1;
    /** @var array<int, int> child object id => index in the list of children */
    private array $childIndexes = [];
    private int $lowestInvalidatedChild = \PHP_INT_MAX;
    /** Counts the changes of the list of children: add(), remove() and clear(). */
    private int $childrenVersion = 0;

    /**
     * @return $this
     */
    public function add(AbstractWidget $widget): static
    {
        $this->childIndexes[spl_object_id($widget)] = \count($this->children);
        $this->children[] = $widget;
        $this->attachChild($widget);
        ++$this->childrenVersion;
        $this->invalidate();

        return $this;
    }

    /**
     * @return $this
     */
    public function remove(AbstractWidget $widget): static
    {
        if (false !== $index = array_search($widget, $this->children, true)) {
            $this->detachChild($this->children[$index]);
            array_splice($this->children, $index, 1);
            $this->childIndexes = [];
            foreach ($this->children as $i => $child) {
                $this->childIndexes[spl_object_id($child)] = $i;
            }
            $this->lowestInvalidatedChild = 0;
            ++$this->childrenVersion;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Remove all child widgets.
     *
     * @return $this
     */
    public function clear(): static
    {
        foreach ($this->children as $child) {
            $this->detachChild($child);
        }
        if ($this->children) {
            $this->children = [];
            $this->childIndexes = [];
            $this->lowestInvalidatedChild = 0;
            ++$this->childrenVersion;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Get all child widgets.
     *
     * @return AbstractWidget[]
     */
    public function all(): array
    {
        return $this->children;
    }

    /**
     * Set whether the container should fill available height.
     *
     * @return $this
     */
    public function expandVertically(bool $expand): static
    {
        if ($this->verticallyExpanded !== $expand) {
            $this->verticallyExpanded = $expand;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Check if the container should fill available height.
     *
     * Returns true if explicitly set, or if any child needs to expand vertically.
     * This allows vertical expansion to propagate up automatically from descendants.
     */
    public function isVerticallyExpanded(): bool
    {
        $revision = $this->getRenderRevision();
        if ($this->isVerticallyExpandedRevision === $revision) {
            return $this->isVerticallyExpandedCache;
        }

        $this->isVerticallyExpandedRevision = $revision;

        if ($this->verticallyExpanded) {
            return $this->isVerticallyExpandedCache = true;
        }

        foreach ($this->all() as $child) {
            if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                return $this->isVerticallyExpandedCache = true;
            }
        }

        return $this->isVerticallyExpandedCache = false;
    }

    /**
     * The lowest index among the children invalidated since the last call, or the number of children.
     *
     * @internal Used by the Renderer to tell whether rows it skipped still hold
     */
    public function takeLowestInvalidatedChild(): int
    {
        $lowest = min($this->lowestInvalidatedChild, \count($this->children));
        $this->lowestInvalidatedChild = \PHP_INT_MAX;

        return $lowest;
    }

    /**
     * The number of times the list of children changed since the container was created.
     *
     * @internal Used by the Renderer to tell whether a hook changed the children while they were laid out
     */
    public function getChildrenVersion(): int
    {
        return $this->childrenVersion;
    }

    /**
     * A direct child was invalidated, so the container changes too; it notes the lowest child that changed, which
     * tells the Renderer whether rows it skipped still hold.
     *
     * @internal Called by invalidate()
     */
    final protected function onChildInvalidated(AbstractWidget $child): void
    {
        // A child the container does not list itself can sit anywhere.
        $this->lowestInvalidatedChild = min($this->lowestInvalidatedChild, $this->childIndexes[spl_object_id($child)] ?? 0);

        $this->invalidate();
    }

    /**
     * Not called in the standard rendering pipeline.
     *
     * The Renderer dispatches all ContainerWidget instances to
     * renderContainer(), which owns layout (direction, gap) and chrome
     * (padding, border, background). This method only exists to satisfy
     * the abstract contract from AbstractWidget.
     *
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        throw new LogicException(\sprintf('"%s" rendering is handled by the Renderer via "renderContainer()"; this method should never be called directly.', static::class));
    }
}
