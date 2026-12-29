<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\CreateUser;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Validation\Application\Validator;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[CoversClass(CreateUser::class)]
final class CreateUserTest extends TestCase
{
    public function testRegistersAndPersistsTheUser(): void
    {
        $users = new InMemoryUserRepository();
        $auditLogger = new RecordingAuditLogger();
        $creator = new CreateUser($users, $this->passingValidator(), $auditLogger);

        $user = $creator->create(
            'Alice@Erpify.Test',
            HashedPassword::fromHash('a-precomputed-hash'),
            Role::AUDIT_READER,
        );

        $this->assertSame([$user], $users->saved);
        $this->assertSame('alice@erpify.test', $user->email());
        $this->assertSame([Role::AUDIT_READER], $user->roles());
    }

    public function testRecordsTheRolesItGaveAgainstThePerson(): void
    {
        $auditLogger = new RecordingAuditLogger();
        $creator = new CreateUser(new InMemoryUserRepository(), $this->passingValidator(), $auditLogger);

        $user = $creator->create(
            'carol@erpify.test',
            HashedPassword::fromHash('a-hash'),
            Role::EDITOR,
            Role::ADMIN,
            Role::EDITOR,
        );

        $this->assertCount(1, $auditLogger->records);
        $record = $auditLogger->records[0];
        $this->assertSame('USER_ROLES_GRANTED', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertInstanceOf(AuditResource::class, $record['resource']);
        $this->assertSame(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $record['resource']->type);
        $this->assertSame($user->getId(), $record['resource']->id);
        $this->assertSame(['previous_roles' => [], 'new_roles' => ['ADMIN', 'EDITOR']], $record['metadata']);
    }

    public function testAllowsARolelessUser(): void
    {
        $users = new InMemoryUserRepository();
        $auditLogger = new RecordingAuditLogger();
        $creator = new CreateUser($users, $this->passingValidator(), $auditLogger);

        $user = $creator->create('bob@erpify.test', HashedPassword::fromHash('another-hash'));

        $this->assertSame([], $user->roles());
        $this->assertCount(1, $users->saved);
    }

    private function passingValidator(): Validator
    {
        $inner = $this->createStub(ValidatorInterface::class);
        $inner->method('validate')->willReturn(new ConstraintViolationList());

        return new Validator($inner);
    }
}
