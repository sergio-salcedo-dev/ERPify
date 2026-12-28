<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Which owned tables one method reaches by the primary key alone, through the entity manager or a generic repository.
 *
 * @internal test support
 */
final readonly class OwnedRowsLoads
{
    /** Calls that take the entity and an id, or the entity alone and hand out its generic repository. */
    private const array LOADS = ['getReference', 'getPartialReference', 'getRepository'];

    public function __construct(
        private SignificantPhpTokens $tokens,
        private OwnedEntityNames $entities,
        private OwnedArgument $argument,
    ) {
    }

    /**
     * @param list<int>          $indices the tokens of the method
     * @param array<int, string> $calls   the method each call names, by where the name is
     *
     * @return list<string>
     */
    public function violationsIn(array $indices, array $calls): array
    {
        $violations = [];

        foreach ($calls as $call => $name) {
            $arguments = $this->tokens->argumentsAt($call + 1);

            if ($this->isALoad($name, $arguments)) {
                $violations[] = \sprintf('%s() reaches an owned or unreadable entity by id alone', $name);
            }
        }

        foreach ($indices as $index) {
            $class = $this->entities->classAt($this->tokens, $index);

            if (null !== $class && '__construct' === $this->tokens->textAt($this->tokens->calleeAt($index))) {
                $violations[] = \sprintf('inherits find() and findBy() over %s', $class);
            }
        }

        return $violations;
    }

    /**
     * `find` is also a name of our own ports, so one whose first argument cannot be read counts only where the source
     * names an entity manager.
     *
     * @param list<int> $arguments
     */
    private function isALoad(string $name, array $arguments): bool
    {
        if ([] === $arguments) {
            return false;
        }

        $table = $this->argument->tableAt($arguments[0]);

        return match (true) {
            '' === $table => false,
            'find' === $name => \count($arguments) > 1 && (null !== $table || $this->entities->reachAManager),
            default => \in_array($name, self::LOADS, true),
        };
    }
}
