<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\IdentityRowLock;
use Erpify\Iam\Identity\Application\RecordGrantedRoles;
use Erpify\Iam\Identity\Application\RecordIdentityAudit;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\SubjectAuditWriteMechanisms;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every audit row the identity module writes naming its subject — `AuditResource::of(FulfilIdentityErasure::
 * SUBJECT_RESOURCE_TYPE, …)`, or a `->record(` of a property typed {@see RecordIdentityAudit} or
 * {@see RecordGrantedRoles}, which write that row for their caller, under `Iam/Identity/Application` — is
 * serialised with that subject's `identity_user` row, so it cannot commit after an erasure's pass over the trail has
 * run. A row that does is residue nothing clears: the erasure redacts only what is committed when it passes.
 *
 * A site is serialised in one of three ways, and the sweep names which ({@see SubjectAuditWriteMechanisms}):
 *  - `row-lock` — the site, or a private method every call of which, sits inside the closure handed to
 *    {@see IdentityRowLock::whileHeld()} or {@see IdentityRowLock::whileHeldByEmail()};
 *  - `locking-read` — the site, or every call of the method holding it, sits inside a `->transactional(` closure, after
 *    a `->…ForUpdate(` read in that same closure;
 *  - `creates-subject` — it, or every call of it, follows a `User::invite(` or a `User::register(` in the same
 *    method, so the audited identity
 *    is created in the transaction that writes the row and no erasure can hold or reach it first;
 *  - `erasure-pass` — not a write: the resource is the target of an anonymising pass over the trail
 *    (`->beginForSubject(`), the use {@see FulfilIdentityErasure} makes of it, and reaches no `->log(`.
 *
 * Anything else is `unserialised`, and the per-file population is PINNED: a writer added without a lock reds
 * as `unserialised`, and a writer added with one reds too until it is listed — which is what keeps the sweep
 * from passing over a selection that stopped matching.
 *
 * Read as tokens, so a docblock naming the constant is no write. **A green proves** each listed site is
 * lexically placed as its mechanism says. It proves nothing about which row a `ForUpdate` read locks (the
 * subject's or another), about a lock taken and released before the write, about a call reached through a
 * callable, a helper in another file or a trait, about the resource type spelled as a literal or reached under
 * an alias, nor about a writer outside `Iam/Identity/Application`. The erasure itself
 * ({@see FulfilIdentityErasure}) spells the constant through `self::` and is outside the sweep by construction.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversNothing]
final class SubjectAuditWriteSerialisationGateTest extends TestCase
{
    private const string SCOPE = '/Iam/Identity/Application/';

    /**
     * @var array<string, string> file under the scope => the mechanism serialising its write
     */
    private const array POPULATION = [
        'ChangeUserRoles.php' => 'locking-read',
        'ChangeUserStatus.php' => 'locking-read',
        'ConfirmTotpFactor.php' => 'locking-read',
        'CreateUser.php' => 'creates-subject',
        'DisableTotpFactor.php' => 'locking-read',
        'EnrolTotpFactor.php' => 'locking-read',
        'GenerateRecoveryCodes.php' => 'locking-read',
        'GiveAccountToOrganization.php' => 'locking-read',
        'InviteUser.php' => 'creates-subject',
        // These two hold no lock themselves: each of their callers does, or has just made the person, and is a site
        // of its own here.
        'RecordGrantedRoles.php' => 'unserialised',
        'RecordIdentityAudit.php' => 'unserialised',
        'RecordInvitationAudit.php' => 'locking-read',
        'RecordLockoutAuditBestEffort.php' => 'row-lock',
        'RecordLockoutNoticeAuditBestEffort.php' => 'row-lock',
        'RecordRecoverySecretAuditBestEffort.php' => 'row-lock',
        'RecordRecoveryThrottleAuditBestEffort.php' => 'row-lock',
        'ResetSecondFactor.php' => 'locking-read',
        'ResweepErasedSubjects.php' => 'erasure-pass',
        'UnlockUserAccount.php' => 'locking-read',
        // In a unit of its own, committed before the operation it guards: the identity's row is read under
        // `FOR UPDATE` by the verifier itself, so its refusal rows are serialised however the caller is shaped.
        'VerifySecondStep.php' => 'locking-read',
    ];

    private const int SITES = 20;

    #[Test]
    public function everySubjectAuditWriteIsSerialisedWithTheSubjectsRow(): void
    {
        $found = [];
        $sites = [];

        foreach (ApiSourceFiles::phpFiles(ApiSourceFiles::root()) as $file) {
            $path = $file->getPathname();

            if (!\str_contains($path, self::SCOPE)) {
                continue;
            }

            foreach ($this->mechanismsOf((string) \file_get_contents($path)) as $mechanism) {
                $sites[] = $mechanism;
                $found[\basename($path)][] = $mechanism;
            }
        }

        $flattened = \array_map(
            static fn (array $mechanisms): string => \implode(',', \array_unique($mechanisms)),
            $found,
        );
        \ksort($flattened);

        $this->assertCount(self::SITES, $sites, 'the sweep no longer matches the subject writes it was built over');
        $this->assertSame(
            self::POPULATION,
            $flattened,
            'A row naming the identity subject must be written under IdentityRowLock or after a locking read in '
            . 'the same transaction; a new writer is listed here once it is.',
        );
    }

    /** The sweep reads one directory, so a caller elsewhere would write unseen. */
    #[Test]
    public function onlyTheSweptDirectoryWritesThroughTheRecorder(): void
    {
        $callers = [];

        foreach (ApiSourceFiles::phpFiles(ApiSourceFiles::root()) as $file) {
            $path = $file->getPathname();

            $code = (string) \file_get_contents($path);

            if (
                \array_any(
                    SubjectAuditWriteMechanisms::RECORDERS,
                    static fn (string $recorder): bool => \str_contains($code, $recorder),
                )
            ) {
                $callers[] = \str_contains($path, self::SCOPE) ? self::SCOPE : $path;
            }
        }

        $this->assertSame([self::SCOPE], \array_values(\array_unique($callers)));
    }

    #[Test]
    public function aWriteThroughTheRecorderIsReadAsOneOfItsCaller(): void
    {
        $this->assertSame(['row-lock', 'unserialised'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function __construct(private RecordIdentityAudit $audit, private Other $other) {}
                public function record(string $id): void {
                    $this->rows->whileHeld($id, function () use ($id): void { $this->audit->record('X', $id); });
                    $this->audit->record('X', $id);
                    $this->other->record('X', $id);
                    $this->audit->recordOfNobody('X');
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteInsideTheRowLockClosureIsSerialised(): void
    {
        $this->assertSame(['row-lock'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function record(string $id): void {
                    $this->rows->whileHeld($id, function () use ($id): void {
                        $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id));
                    });
                }
            }
            PHP));
    }

    #[Test]
    public function aHelperCalledOnlyFromTheClosureIsSerialised(): void
    {
        $this->assertSame(['row-lock'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function record(Email $e): void {
                    $this->rows->whileHeldByEmail($e, function ($id) { $this->log($this->subject($id)); });
                }
                private function subject(string $id): AuditResource {
                    return AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id);
                }
            }
            PHP));
    }

    #[Test]
    public function aPassTargetThatIsNeverLoggedIsNoWrite(): void
    {
        $this->assertSame(['erasure-pass'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function sweep(string $id): void {
                    $subject = AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id);
                    $run = $this->trail->beginForSubject($subject);
                    $this->log('X', null, ['rows' => $run->affectedRows]);
                }
            }
            PHP));
    }

    #[Test]
    public function aPassTargetThatIsAlsoLoggedIsAWrite(): void
    {
        $this->assertSame(['unserialised'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function sweep(string $id): void {
                    $subject = AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id);
                    $this->trail->beginForSubject($subject);
                    $this->log('X', $subject, []);
                }
            }
            PHP));
    }

    #[Test]
    public function aHelperAlsoCalledOutsideTheClosureIsNot(): void
    {
        $this->assertSame(['unserialised'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function record(string $id): void {
                    $this->rows->whileHeld($id, function () use ($id): void { $this->write($id); });
                    $this->write($id);
                }
                private function write(string $id): void {
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id));
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteAfterALockingReadInTheSameTransactionIsSerialised(): void
    {
        $this->assertSame(['locking-read'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function run(string $id): void {
                    $this->tx->transactional(function () use ($id): void {
                        $user = $this->users->findByIdForUpdate($id);
                        $this->audit($id);
                    });
                }
                private function audit(string $id): void {
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id));
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteDirectlyInTheClosureIsJudgedByItsOwnPlace(): void
    {
        $this->assertSame(['unserialised', 'locking-read'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function __construct(private RecordIdentityAudit $audit) {}
                public function run(string $id): void {
                    $this->tx->transactional(function () use ($id): void {
                        $this->audit->record('X', $id);
                        $user = $this->users->findByIdForUpdate($id);
                        $this->audit->record('X', $id);
                    });
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteBeforeTheLockingReadOrWithoutOneIsNot(): void
    {
        $this->assertSame(['unserialised'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function run(string $id): void {
                    $this->tx->transactional(function () use ($id): void {
                        $this->audit($id);
                        $user = $this->users->findByIdForUpdate($id);
                    });
                }
                private function audit(string $id): void {
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id));
                }
            }
            PHP));
        $this->assertSame(['unserialised'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function record(string $id): void {
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id));
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteForAnIdentityCreatedInTheSameMethodIsSerialised(): void
    {
        $this->assertSame(['creates-subject'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function invite(string $e): User {
                    $user = User::invite(Uuid::generate(), $e);
                    $this->grant($user);
                    return $user;
                }
                private function grant(User $u): void {
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $u->id));
                }
            }
            PHP));
    }

    #[Test]
    public function aWriteForAnIdentityRegisteredInTheSameMethodIsSerialised(): void
    {
        $this->assertSame(['creates-subject'], $this->mechanismsOf(<<<'PHP'
            <?php
            final class A {
                public function create(string $e): User {
                    $user = User::register(Uuid::generate(), $e);
                    $this->log(AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $user->id));
                    return $user;
                }
            }
            PHP));
    }

    #[Test]
    public function aMentionInADocblockIsNoWrite(): void
    {
        $this->assertSame([], $this->mechanismsOf(<<<'PHP'
            <?php
            /** Writes AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id). */
            final class A {
                // AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $id)
                public function f(): void {}
            }
            PHP));
    }

    /**
     * @return list<string>
     */
    private function mechanismsOf(string $source): array
    {
        return SubjectAuditWriteMechanisms::of($source);
    }
}
