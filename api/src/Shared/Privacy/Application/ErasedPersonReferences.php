<?php

declare(strict_types=1);

namespace Erpify\Shared\Privacy\Application;

use InvalidArgumentException;

/**
 * How many references to a person an erasure rewrote or removed, kept apart by the module that held them.
 *
 * Each holder names itself with a short lowercase word of its own choosing (`documents`, `preferences`). The
 * caller prints or sums what it is handed and never needs a list of the holders, so a new one appears in the
 * operator's report by existing. The word is constrained to a shape no identifier fits, because it travels to
 * an operator's screen and may travel to a log.
 */
final readonly class ErasedPersonReferences
{
    private const string HOLDER_PATTERN = '/^[a-z][a-z-]{0,31}$/D';

    /**
     * @param array<string, int> $byHolder
     */
    private function __construct(
        private array $byHolder,
    ) {
    }

    public static function none(): self
    {
        return new self([]);
    }

    public static function heldBy(string $holder, int $count): self
    {
        if (1 !== \preg_match(self::HOLDER_PATTERN, $holder)) {
            throw new InvalidArgumentException('A holder of person references is named by a short lowercase word.');
        }

        if ($count < 0) {
            throw new InvalidArgumentException(\sprintf('A count of erased references cannot be %d.', $count));
        }

        return new self([$holder => $count]);
    }

    public function with(self $other): self
    {
        $byHolder = $this->byHolder;

        foreach ($other->byHolder as $holder => $count) {
            $byHolder[$holder] = ($byHolder[$holder] ?? 0) + $count;
        }

        \ksort($byHolder);

        return new self($byHolder);
    }

    public function total(): int
    {
        return \array_sum($this->byHolder);
    }

    /**
     * @return array<string, int> each holder that ran and its count, sorted by holder
     */
    public function byHolder(): array
    {
        return $this->byHolder;
    }
}
