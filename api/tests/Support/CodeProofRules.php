<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The rules of the `code-proof` class of the credential-proof gate, as pure functions over already-resolved input,
 * so each one can be driven over a violation without a dirty entry ever existing in the tree.
 *
 * The invariant: a session-authenticated act proven by the identity's second factor spends a budget of its own —
 * a collaborator implementing {@see self::BUDGET} — in the action the route is bound to, BEFORE it invokes a
 * use-case method whose own body verifies a second-factor proof through one of {@see self::VERIFIERS}. Both halves are
 * recognised by type, never by route: a WebAuthn assertion's budget joins by implementing the interface, and its
 * verifier by being listed beside the TOTP port. An action whose verifying use case proves through
 * `ProveCurrentPassword` re-proves the password too, and is then held to every `credential-affecting` rule as well.
 *
 * Calls are read ({@see PhpCallSites}) inside ONE method body at each level, as {@see CredentialProofRules} reads
 * them, so a spend or a verification reached through a helper, a sibling action or a second-level collaborator reds.
 *
 * @internal test support
 */
final class CodeProofRules
{
    public const string BUDGET = \Erpify\Iam\Identity\Infrastructure\Security\SecondFactorProofBudget::class;

    /**
     * The calls that verify a second-factor proof, by the type of the collaborator they are made on.
     *
     * @var array<class-string, list<string>>
     */
    public const array VERIFIERS = [
        \Erpify\Iam\Identity\Domain\TotpAlgorithm::class => ['matchingStep'],
        \Erpify\Iam\Identity\Application\VerifySecondStep::class => ['verify', 'verifyActive'],
        CredentialProofRules::PROOF => ['ensure'],
    ];

    private const string BUDGET_METHOD = 'ensureWithinBudget';

    /**
     * The proof over the ACTION one `code-proof` route is bound to.
     *
     * `$controllerCollaborators` maps each constructor parameter name to the types it names; `$useCases` maps a
     * parameter name to that collaborator's class source and its own collaborators.
     *
     * @param array<string, list<string>>                                                      $controllerCollaborators
     * @param array<string, array{source: string, collaborators: array<string, list<string>>}> $useCases
     *
     * @return list<string>
     */
    public static function violations(
        string $route,
        string $controllerSource,
        string $action,
        array $controllerCollaborators,
        array $useCases,
    ): array {
        $body = PhpCallSites::methodBodies($controllerSource)[$action] ?? null;

        if (null === $body) {
            return [\sprintf('Route "%s": its controller declares no method %s().', $route, $action)];
        }

        $budget = self::budgetParameter($controllerCollaborators);

        if (null === $budget) {
            return [\sprintf(
                'Route "%s": its controller injects no SecondFactorProofBudget, the budget of its own a code-proof'
                . ' route spends before the proof is evaluated.',
                $route,
            )];
        }

        $calls = PhpCallSites::calls($body);
        $spend = CredentialProofRules::firstCall($calls, $budget, self::BUDGET_METHOD);
        $verifying = self::verifyingCalls($calls, $useCases);

        return [
            ...self::spendAndVerifyViolations($route, $action, $spend, $verifying),
            ...self::passwordViolations($route, $controllerSource, $action, $controllerCollaborators, $useCases),
        ];
    }

    /**
     * @param list<int> $verifying
     *
     * @return list<string>
     */
    private static function spendAndVerifyViolations(
        string $route,
        string $action,
        ?int $spend,
        array $verifying,
    ): array {
        $violations = [];

        if (null === $spend) {
            $violations[] = \sprintf(
                'Route "%s": its %s() never calls ensureWithinBudget() on its SecondFactorProofBudget.',
                $route,
                $action,
            );
        }

        if ([] === $verifying) {
            $violations[] = \sprintf(
                'Route "%s": no use-case method its %s() invokes verifies a second-factor proof.',
                $route,
                $action,
            );
        }

        if (null !== $spend && [] !== $verifying && \min($verifying) < $spend) {
            $violations[] = \sprintf(
                'Route "%s": its controller reaches the verifying use case before it spends its'
                . ' SecondFactorProofBudget.',
                $route,
            );
        }

        return $violations;
    }

    /**
     * No two `code-proof` routes may spend the same budget class: a bucket of its own is what keeps a session that
     * drains one route's budget from refusing the owner on another, so a second route reusing the first's budget
     * reds even though each route alone passes.
     *
     * @param array<string, string> $budgetByRoute route name => the class of the budget its action injects
     *
     * @return list<string>
     */
    public static function sharedBudgetViolations(array $budgetByRoute): array
    {
        $violations = [];

        foreach (\array_count_values($budgetByRoute) as $budget => $routes) {
            if (1 < $routes) {
                $violations[] = \sprintf(
                    'Routes %s spend the same SecondFactorProofBudget (%s); each code-proof route needs its own.',
                    \implode(', ', \array_keys($budgetByRoute, $budget, true)),
                    $budget,
                );
            }
        }

        return $violations;
    }

    /**
     * The class of the first constructor parameter whose declared type implements {@see self::BUDGET}, or null.
     *
     * @param array<string, list<string>> $collaborators
     */
    public static function budgetClass(array $collaborators): ?string
    {
        $parameter = self::budgetParameter($collaborators);

        if (null === $parameter) {
            return null;
        }

        return \array_find(
            $collaborators[$parameter] ?? [],
            static fn (string $type): bool => \is_a($type, self::BUDGET, true),
        );
    }

    /**
     * When the verifying use case re-proves the password, the action owes the password half too: the shared budget,
     * the hasher, and the order between them.
     *
     * @param array<string, list<string>>                                                      $controllerCollaborators
     * @param array<string, array{source: string, collaborators: array<string, list<string>>}> $useCases
     *
     * @return list<string>
     */
    private static function passwordViolations(
        string $route,
        string $controllerSource,
        string $action,
        array $controllerCollaborators,
        array $useCases,
    ): array {
        $reachesPasswordProof = \array_any(
            $useCases,
            static fn (array $useCase): bool => null !== CredentialProofRules::parameterTyped(
                $useCase['collaborators'],
                CredentialProofRules::PROOF,
            ),
        );

        if (!$reachesPasswordProof) {
            return [];
        }

        return CredentialProofRules::proofViolations(
            $route,
            $controllerSource,
            $action,
            $controllerCollaborators,
            $useCases,
        );
    }

    /**
     * Positions, in the action's call list, of every call into a use-case method whose own body verifies a proof.
     *
     * @param list<array{string, string}>                                                      $calls
     * @param array<string, array{source: string, collaborators: array<string, list<string>>}> $useCases
     *
     * @return list<int>
     */
    private static function verifyingCalls(array $calls, array $useCases): array
    {
        $verifying = [];

        foreach ($calls as $position => [$property, $method]) {
            $useCase = $useCases[$property] ?? null;
            $body = null === $useCase ? null : (PhpCallSites::methodBodies($useCase['source'])[$method] ?? null);

            if (null !== $useCase && null !== $body && self::verifies($body, $useCase['collaborators'])) {
                $verifying[] = $position;
            }
        }

        return $verifying;
    }

    /**
     * @param array<string, list<string>> $collaborators
     */
    private static function verifies(string $body, array $collaborators): bool
    {
        $calls = PhpCallSites::calls($body);

        return \array_any(
            self::VERIFIERS,
            static fn (array $methods, string $type): bool => \array_any(
                $methods,
                static fn (string $method): bool => null !== CredentialProofRules::firstCall(
                    $calls,
                    CredentialProofRules::parameterTyped($collaborators, $type),
                    $method,
                ),
            ),
        );
    }

    /**
     * The first constructor parameter whose declared type implements {@see self::BUDGET}.
     *
     * @param array<string, list<string>> $collaborators
     */
    private static function budgetParameter(array $collaborators): ?string
    {
        return \array_find_key(
            $collaborators,
            static fn (array $types): bool => \array_any(
                $types,
                static fn (string $type): bool => \is_a($type, self::BUDGET, true),
            ),
        );
    }
}
