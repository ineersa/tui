<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * Rows that reached the scrollback are not visited again by an ordinary frame.
 */
class ScrollbackSkipTest extends TestCase
{
    /** Four finalized two-row messages with a one-row gap, then a live two-row tail: the first three messages end up in the scrollback. */
    private const array SCREEN_4 = [['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2']];

    private const array SCREEN_6 = [['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2'], ['', 'A3', 'B3', '', 'L1', 'L2']];

    public function testRowsInTheScrollbackAreNotVisitedAgain()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->assertSame(self::SCREEN_4, $this->screens($screen));
        $this->assertSame([2, 2, 2, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));

        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([2, 2, 2], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3), 'a row in the scrollback is neither prepared nor rendered');
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([4, 2], [$tail->visits, $tail->renders]);
        $this->assertSame([self::SCREEN_4[0], ['B3', '', 'L1', 'L2 changed']], $this->screens($screen));
    }

    public function testAReplayWithoutChangesVisitsNoRow()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->forgetVisits([...$committed, $tail]);

        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame([[0, 0], [0, 0], [0, 0], [0, 0], [0, 0]], array_map(static fn (CountingTextWidget $widget): array => [$widget->visits, $widget->renders], [...$committed, $tail]));
        $this->assertSame(self::SCREEN_4, $this->screens($screen));
    }

    public function testAChangedRowInTheScrollbackIsRenderedAgain()
    {
        [$tui, $screen, , $committed] = $this->createLongList(4);
        $this->forgetVisits($committed);

        $committed[1]->setText("A1 changed\nB1 changed");
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame([0, 1, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([['A0', 'B0', '', 'A1 changed', 'B1 changed', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2']], $this->screens($screen));
    }

    public function testRowsStayRightWhenARowAboveTheListComesAndGoes()
    {
        [$tui, $screen, $list, $committed] = $this->createLongList(6);
        $this->assertSame(self::SCREEN_6, $this->screens($screen));

        // Rows above a finalized widget need a full render to change.
        $tui->remove($list);
        $tui->add($popup = (new TextWidget('popup'))->transient());
        $tui->add($list);
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame([['popup', ...self::SCREEN_6[0]], self::SCREEN_6[1]], $this->screens($screen));
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));

        $tui->remove($popup);
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame(self::SCREEN_6, $this->screens($screen));

        // Without the full render the next ordinary frame skips the rows again.
        $list->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([[...self::SCREEN_6[0], '', 'A3'], ['B3', '', 'L1', 'L2', '', 'footer']], $this->screens($screen));
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
    }

    public function testRowsSkippedBeforeAFullRenderAreNotReusedAfterwards()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->forgetVisits([...$committed, $tail]);
        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([0, 0, 0], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3), 'the first three messages were skipped');

        // A full render places every row again; the rows skipped before it are not the ones it placed.
        $committed[0]->setText("A0 changed\nB0 changed\nC0 changed");
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame([['A0 changed', 'B0 changed', 'C0 changed', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2 changed']], $this->screens($screen));
        $this->forgetVisits([...$committed, $tail]);

        $tail->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A0 changed', 'B0 changed', 'C0 changed', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2 changed again']], $this->screens($screen));
        $this->assertSame([0, 0, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([0, 0, 0, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 'the rows the full render placed are skipped again');
    }

    public function testAContainerRenderedWithoutPlacementIsWalkedWithIt()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $list->add((new CountingTextWidget("A0\nB0"))->finalize());
        $nested = new ContainerWidget();
        $nested->setStyle(new Style(direction: Direction::Vertical));
        $nested->add($y = new CountingTextWidget('Y0'));
        $nested->add($x = (new CountingTextWidget("X0\nX1"))->finalize());
        $list->add($nested);
        $list->add($tail = new CountingTextWidget("L1\nL2\nL3"));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();
        $expected = [['A0', 'B0', '', 'Y0', 'X0', 'X1'], ['', 'L1', 'L2', 'L3']];
        $this->assertSame($expected, $this->screens($screen));

        // A flag of a row in the scrollback changed: its message is rendered again, first without placement.
        $y->transient();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame($expected, $this->screens($screen));
    }

    public function testAChildThatTakesNoRowStillCountsForTheGapBeforeAFillingChild()
    {
        [$tui, $screen] = $this->createScreenTui(8);
        $list = new ContainerWidget();
        $list->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $list->add((new CountingTextWidget('A'))->finalize());
        $list->add(new EmptyWidget());
        $filling = new ContainerWidget();
        $filling->setStyle(new Style(direction: Direction::Vertical));
        $filling->add(new CountingTextWidget('F'));
        $filling->expandVertically(true);
        $list->add($filling);
        $list->add($big = new CountingTextWidget("M1\nM2\nM3\nM4\nM5\nM6\nM7\nM8"));
        $list->add(new CountingTextWidget('T'));
        $tui->add($list);
        $tui->add(new CountingTextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();

        // The big message goes without a full render: the message before the tail fills the rows that are left.
        $big->setStyle(new Style(hidden: true));
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['', '', 'F', '', '', 'T', '', 'footer']], $this->screens($screen));
    }

    public function testASkippedWidgetDoesNotRunItsBeforeRenderHook()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->add($hook = (new CountingTextWidget("A\nB"))->finalize());
        $list->add((new TextWidget("C\nD\nE\nF"))->finalize());
        $list->add(new TextWidget('tail'));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', 'B', 'C'], ['D', 'E', 'F', 'tail']], $this->screens($screen));
        $this->assertSame([1, 2], [$hook->renders, $hook->visits]);

        // The list is laid out again for its new footer; the rows of the hook are in the scrollback.
        $list->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', 'B', 'C', 'D'], ['E', 'F', 'tail', 'footer']], $this->screens($screen));
        $this->assertSame([1, 2], [$hook->renders, $hook->visits], 'a row in the scrollback is not visited');
    }

    public function testRowsSkippedStaySkippedWhenAChildIsAdded()
    {
        [$tui, $screen, $list, $committed, $tail] = $this->createLongList(4);
        $this->assertSame(self::SCREEN_4, $this->screens($screen));

        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([2, 2, 2], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3));
        $this->forgetVisits($committed);

        // A message is appended: the rows skipped before are still the same rows; the last committed message
        // reaches the scrollback with this frame and is walked once more.
        $list->add(new TextWidget('new'));
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([0, 0, 0, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 'a child added below does not bring the rows in the scrollback back into the walk');
        $this->assertSame([['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3', 'B3'], ['L1', 'L2 changed', '', 'new']], $this->screens($screen));

        $this->forgetVisits($committed);
        $tail->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([0, 0, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));
        $this->assertSame([['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3', 'B3'], ['L1', 'L2 changed again', '', 'new']], $this->screens($screen));
    }

    public function testRowsAreNotLostWhenAHookChangesTheChildrenWhileTheyAreLaidOut()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($hidden = (new TextWidget('hidden'))->setStyle(new Style(hidden: true)));
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2\nL3"));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'L3']], $this->screens($screen));

        // The hook runs while the root lays out its children again: a child goes and the live rows grow by one.
        $live->hook = static function (TextWidget $widget) use ($tui, $hidden): void {
            $tui->remove($hidden);
            $widget->setText("L1\nL2\nL3\nL4");
        };
        $live->setText("L1\nL2\nL3 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2', 'L3', 'L4']], $this->screens($screen));
    }

    public function testAChildAHookAddsDuringTheLayoutIsShownByTheNextFrame()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2"));
        $tui->add((new TextWidget('footer'))->finalize());
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'footer']], $this->screens($screen));

        // The hook runs while the root lays out its skipped row and the rest again: it adds a child.
        // A layout goes over the children it started with, so the new child comes with the next frame.
        $live->hook = static function () use ($tui): void {
            $tui->add((new TextWidget('N'))->finalize());
        };
        $live->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['B', 'L1', 'L2 changed', 'footer']], $this->screens($screen));

        $live->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2 changed again', 'footer', 'N']], $this->screens($screen));
    }

    public function testAChildKeepsItsRowsWhenAHookReplacesAnotherAndTheCountStays()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($hidden = (new TextWidget('hidden'))->setStyle(new Style(hidden: true)));
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2\nL3"));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'L3']], $this->screens($screen));

        // The hook runs while the root lays out its skipped row and the rest again: a hidden child goes and
        // another one comes, so the root still has four children and B sits one index lower than before.
        $live->hook = static function (TextWidget $widget) use ($tui, $hidden): void {
            $tui->remove($hidden);
            $tui->add((new TextWidget('hidden too'))->setStyle(new Style(hidden: true)));
            $widget->setText("L1\nL2\nL3\nL4");
        };
        $live->setText("L1\nL2\nL3 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2', 'L3', 'L4']], $this->screens($screen));
    }

    public function testAnAlignedAncestorDoesNotShiftTheRowsSkippedWithTheirGaps()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $page = new ContainerWidget();
        $page->setStyle(new Style(direction: Direction::Vertical, align: Align::Right));
        $list = new ContainerWidget();
        $list->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $list->add((new TextWidget('A'))->finalize());
        $list->add((new TextWidget('B'))->finalize());
        $page->add($list);
        $page->add(new TextWidget("T1\nT2\nT3\nT4\nT5"));
        $tui->add($page);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', '', 'B'], ['T2', 'T3', 'T4', 'T5']], $this->screens($screen));

        // The list is laid out again for a child that takes no row: of the list only its skipped rows are
        // left, and a gap is among them.
        $list->add(new ContainerWidget());
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', '', 'B'], ['T2', 'T3', 'T4', 'T5']], $this->screens($screen));
    }

    public function testAFillingChildAfterSkippedRowsCountsEachGapOnce()
    {
        [$tui, $screen] = $this->createScreenTui(12);
        $list = new ContainerWidget();
        $list->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $list->add((new TextWidget('A'))->finalize());
        $list->add((new TextWidget('B'))->finalize());
        $list->add($filling = new NumberedRowsWidget('F'));
        $filling->expandVertically(true);
        $list->add($tall = new TextWidget("T1\nT2\nT3\nT4\nT5\nT6\nT7\nT8"));
        $tui->add($list);
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', '', 'B'], ['', 'F1', '', 'T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'footer']], $this->screens($screen));

        // The tall block goes without a full render: the filling child takes the rows that are left.
        $tall->setStyle(new Style(hidden: true));
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', '', 'B'], ['', '', '', '', 'F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'footer']], $this->screens($screen));
    }

    public function testAContainerThatKeysItsChildrenIsWalkedLikeAnyOther()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $keyed = new NamedChildrenContainer();
        $keyed->add((new TextWidget('header'))->finalize());
        $keyed->add($body = new TextWidget("B1\nB2\nB3\nB4"));
        $tui->add($keyed);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['header'], ['B1', 'B2', 'B3', 'B4']], $this->screens($screen));

        // The next frame finds a row of the list in the scrollback.
        $body->setText("B1\nB2\nB3 changed\nB4");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['header'], ['B1', 'B2', 'B3 changed', 'B4']], $this->screens($screen));
    }

    public function testAContainerThatOrdersItsChildrenItselfIsWalkedInFull()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $ordered = new ReversedChildrenContainer();
        $ordered->add(new TextWidget("L1\nL2\nL3"));
        $ordered->add((new TextWidget('A'))->finalize());
        $ordered->add($b = (new TextWidget('B'))->finalize());
        $tui->add($ordered);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['B'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));

        // The list is laid out again for a restyle: the row of B in the scrollback is skipped.
        $ordered->setStyle(new Style(direction: Direction::Vertical));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['B'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));

        // B changes: it is the first listed child, though it is the last one added.
        $b->setText("B1\nB2");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['B', 'B2'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));
    }

    private function forgetVisits(array $widgets): void
    {
        array_map(static fn (CountingTextWidget $widget) => $widget->visits = $widget->renders = 0, $widgets);
    }

    /** The scrollback and the screen, trailing blanks trimmed. */
    private function screens(ScreenBuffer $screen): array
    {
        $trim = static fn (array $lines): array => array_map(static fn (string $line): string => rtrim($line), $lines);

        return [$trim($screen->getScrollback()), $trim($screen->getLines())];
    }

    /**
     * A committed-regions Tui on a 40x$rows screen showing four finalized two-row messages with a
     * one-row gap, followed by a live two-row tail.
     *
     * @return array{Tui, ScreenBuffer, ContainerWidget, list<CountingTextWidget>, CountingTextWidget}
     */
    private function createLongList(int $rows): array
    {
        [$tui, $screen] = $this->createScreenTui($rows);
        $list = new ContainerWidget();
        $list->setStyle(new Style(direction: Direction::Vertical, gap: 1));
        $committed = [];
        for ($i = 0; $i < 4; ++$i) {
            $list->add($committed[] = (new CountingTextWidget("A{$i}\nB{$i}"))->finalize());
        }
        $list->add($tail = new CountingTextWidget("L1\nL2"));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();

        return [$tui, $screen, $list, $committed, $tail];
    }

    /**
     * @return array{Tui, ScreenBuffer}
     */
    private function createScreenTui(int $rows): array
    {
        $screen = new ScreenBuffer(40, $rows);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn($rows);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));
        $tui = new Tui(terminal: $terminal, committedRegions: true);
        $tui->start();

        return [$tui, $screen];
    }
}

class CountingTextWidget extends TextWidget
{
    public int $visits = 0;
    public int $renders = 0;

    public function beforeRender(): void
    {
        ++$this->visits;
    }

    public function render(RenderContext $context): array
    {
        ++$this->renders;

        return parent::render($context);
    }
}

final class EmptyWidget extends AbstractWidget
{
    public function render(RenderContext $context): array
    {
        return [];
    }
}

/** A text widget that runs a hook once, in the first beforeRender() after the hook was set. */
final class HookedTextWidget extends TextWidget
{
    public ?\Closure $hook = null;

    public function beforeRender(): void
    {
        if (null !== $hook = $this->hook) {
            $this->hook = null;
            $hook($this);
        }
    }
}

/** As many numbered rows as the layout gives it. */
final class NumberedRowsWidget extends AbstractWidget implements VerticallyExpandableInterface
{
    private bool $expanded = false;

    public function __construct(private readonly string $label)
    {
    }

    public function expandVertically(bool $expand): static
    {
        $this->expanded = $expand;
        $this->invalidate();

        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        return $this->expanded;
    }

    public function render(RenderContext $context): array
    {
        $rows = $context->getRows();

        return 0 < $rows ? array_map(fn (int $row): string => $this->label.$row, range(1, $rows)) : [];
    }
}

/** Lists the children it was given under names of its own. */
final class NamedChildrenContainer extends ContainerWidget
{
    /** @var array<string, AbstractWidget> */
    private array $named = [];

    public function add(AbstractWidget $widget): static
    {
        $this->named['part'.\count($this->named)] = $widget;

        return parent::add($widget);
    }

    public function all(): array
    {
        return $this->named;
    }
}

/** Lists the children it was given in the opposite order. */
final class ReversedChildrenContainer extends ContainerWidget
{
    /** @var list<AbstractWidget> */
    private array $added = [];

    public function add(AbstractWidget $widget): static
    {
        $this->added[] = $widget;

        return parent::add($widget);
    }

    public function all(): array
    {
        return array_reverse($this->added);
    }
}
