<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\OutOfBoundsException;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ConcatenatedLineBuffer;

class ConcatenatedLineBufferTest extends TestCase
{
    public function testGetLineThrowsOnOutOfBoundsIndex()
    {
        $this->expectException(OutOfBoundsException::class);

        new ConcatenatedLineBuffer([new ArrayLineBuffer(['A'])])->getLine(1);
    }

    public function testSliceThrowsOnNegativeLength()
    {
        $this->expectException(OutOfBoundsException::class);

        new ConcatenatedLineBuffer([new ArrayLineBuffer(['A'])])->slice(0, -1);
    }

    public function testSliceReadsTheLinesWhateverTheBuffers()
    {
        // Buffers of different sizes, among them empty and nested ones: the buffer holding the first
        // line of a slice is found by bisection, the rest is read forward.
        $lines = array_map(static fn (int $i): string => 'L'.$i, range(0, 200));
        $buffers = [];
        $next = 0;
        foreach ([3, 0, 1, 7, 2, 0, 5, 1, 4, 178] as $size) {
            $buffers[] = new ArrayLineBuffer(\array_slice($lines, $next, $size));
            $next += $size;
        }
        $buffer = new ConcatenatedLineBuffer([
            new ConcatenatedLineBuffer(\array_slice($buffers, 0, 3)),
            new ArrayLineBuffer([]),
            ...\array_slice($buffers, 3),
        ]);

        for ($offset = 0; $offset <= 201; ++$offset) {
            foreach ([0, 1, 2, 5, 40, 201] as $length) {
                $this->assertSame(\array_slice($lines, $offset, $length), $buffer->slice($offset, $length), "offset $offset, length $length");
            }
        }
        $this->assertSame($lines, $buffer->toArray());
        $this->assertSame('L150', $buffer->getLine(150));
        $this->assertSame(['L198', 'L199', 'L200'], $buffer->slice(198, 50));
    }
}
