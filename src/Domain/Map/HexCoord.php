<?php

declare(strict_types=1);

namespace Everrond\Domain\Map;

/**
 * Odd-r horizontal offset hex coordinate mathematics (pointy-top hex grid).
 *
 * Rows r = 0..H-1 are perfectly horizontal (North/South sea borders are straight horizontal bands),
 * and columns q = 0..W-1 are vertical (West/East mountain ranges are straight vertical walls).
 * Odd rows shift half a hex to the right.
 */
final readonly class HexCoord
{
    /** @var list<array{0: int, 1: int}> */
    private const array EVEN_ROW_DIRECTIONS = [
        [1, 0],
        [0, -1],
        [-1, -1],
        [-1, 0],
        [-1, 1],
        [0, 1],
    ];

    /** @var list<array{0: int, 1: int}> */
    private const array ODD_ROW_DIRECTIONS = [
        [1, 0],
        [1, -1],
        [0, -1],
        [-1, 0],
        [0, 1],
        [1, 1],
    ];

    public function __construct(
        public int $q,
        public int $r,
    ) {}

    /**
     * Converts odd-r offset coordinates to cube coordinates (x, y, z) where x + y + z = 0.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public function toCube(): array
    {
        $x = $this->q - (($this->r - ($this->r & 1)) >> 1);
        $z = $this->r;
        $y = -$x - $z;
        return [$x, $y, $z];
    }

    public function distanceTo(self $other): int
    {
        [$x1, $y1, $z1] = $this->toCube();
        [$x2, $y2, $z2] = $other->toCube();
        return (int) ((abs($x1 - $x2) + abs($y1 - $y2) + abs($z1 - $z2)) / 2);
    }

    /**
     * Returns the 6 neighboring hexes in clockwise order (opposite of index i is (i + 3) % 6).
     *
     * @return list<self>
     */
    public function neighbors(): array
    {
        $dirs = ($this->r & 1) === 1 ? self::ODD_ROW_DIRECTIONS : self::EVEN_ROW_DIRECTIONS;
        $result = [];
        foreach ($dirs as [$dq, $dr]) {
            $result[] = new self($this->q + $dq, $this->r + $dr);
        }
        return $result;
    }

    public function key(): string
    {
        return $this->q . ':' . $this->r;
    }
}
