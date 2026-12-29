<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\CodeProofRules;
use Erpify\Tests\Support\CredentialProofPolicy;
use Erpify\Tests\Support\CredentialProofRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The gate over the real tree: every route the router declares is classified in
 * `api/.credential-proof-policy`, no line outlives its route, an `anonymous` route is one the firewall
 * actually exempts, and every `credential-affecting` route's controller spends the shared
 * `CurrentPasswordProofThrottle` budget in the action bound to it, verifies the submitted password, and only
 * then invokes a use-case method that calls `ProveCurrentPassword::ensure()`; and every `code-proof` route's
 * controller spends a `SecondFactorProofBudget` of its own before it invokes a use-case method that verifies the
 * second-factor proof.
 *
 * The failure it exists for is a fourth credential route arriving with every other gate green.
 *
 * @internal
 */
#[CoversClass(CodeProofRules::class)]
#[CoversClass(CredentialProofPolicy::class)]
#[CoversClass(CredentialProofRules::class)]
final class CredentialProofGateTest extends TestCase
{
    /**
     * Every assertion below is satisfied by an empty universe, so a reader that stopped resolving the
     * manifest or the attributes would turn them vacuously green.
     */
    public function testTheSweepReachesTheRouteInventoryAndTheControllers(): void
    {
        $policy = $this->policy();

        $this->assertGreaterThanOrEqual(
            30,
            \count($policy->routePaths()),
            'The route manifest resolved almost nothing.',
        );
        $this->assertArrayHasKey(
            'iam_me_change_password',
            $policy->actionsByRoute(),
            'The #[Route] reflection no longer reaches the Identity controllers.',
        );
    }

    /**
     * The three acts that motivated the rule stay under it, and so do the enrolment of a second factor and the issue
     * of its recovery codes, which create credentials of the caller's own: reclassifying one as `ordinary` would pass
     * every other assertion here, which is the direction the registry cannot judge on its own.
     */
    public function testTheKnownCredentialActsStayClassifiedAsCredentialAffecting(): void
    {
        $registry = $this->policy()->registry();
        $routes = [
            'iam_me_change_password',
            'iam_me_mint_recovery_secret',
            'iam_me_revoke_recovery_secret',
            'iam_me_enrol_totp',
            'iam_me_generate_recovery_codes',
        ];

        foreach ($routes as $route) {
            $this->assertSame(CredentialProofRules::CREDENTIAL_AFFECTING, $registry[$route]['class'] ?? null, $route);
        }
    }

    /**
     * The three routes through which a stolen administrator session could plant or remove an administrator, and the
     * one through which it could strip another person's second factor, stay under the proof. Reclassifying one as
     * `ordinary` passes every other assertion here, so the classification itself is pinned.
     */
    public function testTheAdministrativeAuthorityActsStayClassifiedAsCredentialAffecting(): void
    {
        $registry = $this->policy()->registry();
        $routes = [
            'backoffice_invitation_create',
            'backoffice_user_change_roles',
            'backoffice_user_change_status',
            'backoffice_user_reset_second_factor',
        ];

        foreach ($routes as $route) {
            $this->assertSame(CredentialProofRules::CREDENTIAL_AFFECTING, $registry[$route]['class'] ?? null, $route);
        }
    }

    /**
     * The erasures are pinned too: one document, every version of a series, a person's identity, and a person's
     * place in the organization, which ends in one: none can be undone even from a backup, so a stolen session
     * must not be enough.
     * Reclassifying one `ordinary` passes every other assertion here, so the classification itself is pinned.
     */
    public function testTheErasuresStayClassifiedAsCredentialAffecting(): void
    {
        $registry = $this->policy()->registry();

        $erasures = ['documents_erase', 'documents_series_erase', 'backoffice_user_erase', 'backoffice_user_remove'];

        foreach ($erasures as $route) {
            $this->assertSame(CredentialProofRules::CREDENTIAL_AFFECTING, $registry[$route]['class'] ?? null, $route);
        }
    }

    /**
     * The two acts proven by the second factor stay in its class: the enrolment's confirmation and the factor's
     * disable. Reclassifying either `ordinary` passes every other assertion here.
     */
    public function testTheSecondFactorActsStayClassifiedAsCodeProof(): void
    {
        $registry = $this->policy()->registry();

        foreach (['iam_me_confirm_totp', 'iam_me_disable_totp'] as $route) {
            $this->assertSame(CredentialProofRules::CODE_PROOF, $registry[$route]['class'] ?? null, $route);
        }
    }

    public function testEveryCodeProofRouteSpendsItsOwnBudgetBeforeTheProofIsVerified(): void
    {
        $policy = $this->policy();
        $actions = $policy->actionsByRoute();
        $violations = [];
        $budgets = [];

        foreach ($policy->registry() as $route => $entry) {
            if (CredentialProofRules::CODE_PROOF !== $entry['class']) {
                continue;
            }

            $targets = $actions[$route] ?? [];
            $unresolved = CredentialProofRules::actionViolations($route, $targets);
            $target = $targets[0] ?? null;

            if ([] !== $unresolved || null === $target) {
                $violations = [...$violations, ...$unresolved];

                continue;
            }

            $collaborators = CredentialProofPolicy::collaborators($target['class']);
            $budgets[$route] = CodeProofRules::budgetClass($collaborators) ?? '';

            $violations = [
                ...$violations,
                ...CodeProofRules::violations(
                    $route,
                    CredentialProofPolicy::sourceOf($target['class']),
                    $target['method'],
                    $collaborators,
                    CredentialProofPolicy::useCasesOf($target['class']),
                ),
            ];
        }

        $this->assertCount(2, $budgets, 'the sweep no longer reaches the two code-proof routes');
        $this->assertSame([], [...$violations, ...CodeProofRules::sharedBudgetViolations($budgets)]);
    }

    public function testEveryRouteIsClassifiedAndEveryClassificationStillNamesARoute(): void
    {
        $policy = $this->policy();

        $this->assertSame(
            [],
            CredentialProofRules::bijectionViolations(\array_keys($policy->routePaths()), $policy->registry()),
        );
    }

    public function testEveryAnonymousRouteIsOneTheFirewallExempts(): void
    {
        $policy = $this->policy();

        $this->assertNotEmpty($policy->publicPatterns(), 'api/.public-access-exemptions resolved nothing.');
        $this->assertSame([], CredentialProofRules::anonymousViolations(
            $policy->registry(),
            $policy->routePaths(),
            $policy->publicPatterns(),
        ));
    }

    public function testEveryCredentialAffectingRouteSpendsTheBudgetAndProvesTheCurrentPassword(): void
    {
        $policy = $this->policy();
        $actions = $policy->actionsByRoute();
        $violations = [];

        foreach ($policy->registry() as $route => $entry) {
            if (CredentialProofRules::CREDENTIAL_AFFECTING !== $entry['class']) {
                continue;
            }

            $targets = $actions[$route] ?? [];
            $unresolved = CredentialProofRules::actionViolations($route, $targets);
            $target = $targets[0] ?? null;

            if ([] !== $unresolved || null === $target) {
                $violations = [...$violations, ...$unresolved];

                continue;
            }

            $violations = [
                ...$violations,
                ...CredentialProofRules::proofViolations(
                    $route,
                    CredentialProofPolicy::sourceOf($target['class']),
                    $target['method'],
                    CredentialProofPolicy::collaborators($target['class']),
                    CredentialProofPolicy::useCasesOf($target['class']),
                ),
            ];
        }

        $this->assertSame([], $violations);
    }

    public function testTheProofTheseRoutesReachAlsoTakesTheSecondStep(): void
    {
        $proof = CredentialProofRules::PROOF;

        $this->assertSame([], CredentialProofRules::secondStepViolations(
            CredentialProofPolicy::sourceOf($proof),
            CredentialProofPolicy::collaborators($proof),
        ));
    }

    private function policy(): CredentialProofPolicy
    {
        return CredentialProofPolicy::fromApiRoot(\dirname(__DIR__, 3));
    }
}
