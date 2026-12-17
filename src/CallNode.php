<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp;

/** @internal */
final class CallNode
{
    public int $calls = 0;

    /**
     * Accumulated metric values across all calls to this node, packed as signed
     * 64-bit integers in metric order (8 bytes per parsed metric).
     */
    public string $values;

    /** @var array<int, self> keyed by fnIdx; -1 reserved for the synthetic root */
    public array $children = [];

    public function __construct(
        public readonly int $fnIdx,
        public readonly int $metricCount,
    ) {
        $this->values = str_repeat("\0", $metricCount * 8);
    }

    public function valueAt(int $metricIdx): int
    {
        $unpacked = unpack('q', $this->values, $metricIdx * 8);
        if (false === $unpacked) {
            return 0;
        }

        $value = $unpacked[1] ?? null;

        return is_int($value) ? $value : 0;
    }

    /**
     * @param list<int> $deltas one delta per parsed metric, in metric order
     */
    public function addValues(array $deltas): void
    {
        $current = unpack('q*', $this->values);
        if (false === $current) {
            return;
        }

        $values = [];
        foreach ($deltas as $metricIdx => $delta) {
            $existing = $current[$metricIdx + 1] ?? null;
            $values[] = (is_int($existing) ? $existing : 0) + $delta;
        }

        $this->values = pack('q*', ...$values);
    }

    public function addValue(int $metricIdx, int $delta): void
    {
        if (0 === $delta) {
            return;
        }

        $this->values = substr_replace(
            $this->values,
            pack('q', $this->valueAt($metricIdx) + $delta),
            $metricIdx * 8,
            8,
        );
    }

    /**
     * @param list<int> $values one value per parsed metric, in metric order
     */
    public function setValues(array $values): void
    {
        $this->values = pack('q*', ...$values);
    }
}
