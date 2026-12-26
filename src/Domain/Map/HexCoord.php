<?php

declare(strict_types=1);

namespace Everrond\Domain\Map;

/**
 * Axial hex coordinate mathematics (pointy-top hex grid).
 */
final readonly class HexCoord
{
    /** @var list<array{0: int, 1: int}> */
    private const array DIRECTIONS = [
        [1, 0],
        [1, -1],
        [0, -1],
        [-1, 0],
        [-1, 1],
        [0, 1],
    ];

    public function __construct(
        public int $q,
        public int $r,
    ) {}

    public function distanceTo(self $other): int
    {
        $dq = $this->q - $other->q;
        $dr = $this->r - $other->r;
        $ds = (-$this->q - $this->r) - (-$other->q - $other->r);
        return (int) ((abs($dq) + abs($dr) + abs($ds)) / 2);
    }

    /**
     * @return list<self>
     */
    public function neighbors(): array
    {
        $result = [];
        foreach (self::DIRECTIONS as [$dq, $dr]) {
            $result[] = new self($this->q + $dq, $this->r + $dr);
        }
        return $result;
    }

    public function key(): string
    {
        return $this->q . ':' . $this->r;
    }
}
