<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\TenantRoutes;
use OutOfBoundsException;

/**
 * The request each route answers with success when its caller owns everything it names. The path and the method come
 * from the manifest; only a payload has to be written here, and a write route without one is refused rather than
 * sent empty, because an empty request is refused before anything is looked up.
 *
 * @internal
 */
final readonly class TenantRouteRequests
{
    /** What the seeded upload declared, byte for byte. */
    public const string UPLOADED = "%PDF-1.7\nuploaded by the harness";

    /** The write routes that read no payload. */
    private const array WITHOUT_PAYLOAD = [
        'backoffice_bank_account_delete',
        'backoffice_bank_delete',
        'backoffice_bank_logo_remove',
        'backoffice_user_avatar_remove',
        'backoffice_user_invitation_resend',
        'backoffice_user_invitation_revoke',
        'backoffice_user_unlock',
    ];

    /** A filter that rows of both organizations satisfy, by list. */
    private const array FILTERS = [
        'backoffice_bank_search' => ['name', 'contains', 'Bank'],
        'backoffice_bank_account_collection_search' => ['holderName', 'contains', 'Holder'],
        'documents_list' => ['state', 'eq', 'ready'],
        'backoffice_user_search' => ['status', 'eq', 'ACTIVE'],
        'backoffice_audit_timeline_search' => ['resourceType', 'eq', 'Bank'],
    ];

    /** The lists that take no filter at all. */
    private const array UNFILTERABLE = ['backoffice_bank_account_search', 'organization_member_search'];

    /** @var array<string, mixed> */
    private array $manifest;

    public function __construct()
    {
        $this->manifest = TenantRoutes::manifest(\dirname(__DIR__, 4));
    }

    /**
     * @param array<string, string> $path    the path parameters
     * @param array<string, string> $payload what replaces the payload's own values
     * @param array<string, mixed>  $query
     */
    public function to(string $route, array $path = [], array $payload = [], array $query = []): WireRequest
    {
        $method = Dig::string($this->manifest, $route, 'methods', 0);
        $uri = Dig::string($this->manifest, $route, 'path');

        foreach ($path as $parameter => $value) {
            $uri = \str_replace(\sprintf('{%s}', $parameter), \rawurlencode($value), $uri);
        }

        if ('documents_upload_content' === $route) {
            $query['filename'] = 'uploaded.pdf';
        }

        $uri .= [] === $query ? '' : '?' . \http_build_query($query);

        if ('GET' === $method || \in_array($route, self::WITHOUT_PAYLOAD, true)) {
            return new WireRequest($method, $uri);
        }

        return match ($route) {
            'backoffice_bank_logo_set', 'backoffice_user_avatar_set' => new WireRequest(
                $method,
                $uri,
                (string) \file_get_contents(\dirname(__DIR__, 3) . '/Fixtures/Images/valid.png'),
                'image/png',
            ),
            'documents_upload_content' => new WireRequest(
                $method,
                $uri,
                self::UPLOADED,
                'application/octet-stream',
            ),
            default => new WireRequest(
                $method,
                $uri,
                \json_encode([...$this->payload($route), ...$payload], JSON_THROW_ON_ERROR),
            ),
        };
    }

    /**
     * @return array<string, mixed> the query that filters a list; empty for one that takes no filter
     */
    public static function filterOf(string $route): array
    {
        if (\in_array($route, self::UNFILTERABLE, true)) {
            return [];
        }

        $filter = self::FILTERS[$route] ?? throw new OutOfBoundsException(\sprintf(
            'The harness has no filter for "%s". Write one that a row of each organization satisfies.',
            $route,
        ));

        return self::filter(...$filter);
    }

    /**
     * @return array<string, mixed>
     */
    public static function filter(string $field, string $operator, string $value): array
    {
        return [
            'limit' => '100',
            'filters' => [['field' => $field, 'operator' => $operator, 'value' => $value]],
        ];
    }

    /**
     * What a payload property holds when it names nothing that exists.
     */
    public static function absent(string $value): string
    {
        return Uuid::isValid($value) ? Uuid::generate() : self::iban();
    }

    /**
     * A Spanish IBAN nobody holds: twenty random digits and the check digits they ask for.
     */
    public static function iban(): string
    {
        $account = '';

        while (\strlen($account) < 20) {
            $account .= \random_int(0, 9);
        }

        // ISO 13616: the country code as numbers (E = 14, S = 28) and two zeros go last, then mod 97.
        $remainder = 0;

        foreach (\str_split($account . '142800') as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }

        return \sprintf('ES%02d%s', 98 - $remainder, $account);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $route): array
    {
        $fresh = \strtoupper(\bin2hex(\random_bytes(5)));
        $proof = ['currentPassword' => TwoOrganizations::PASSWORD];
        $upload = [
            'size' => \strlen(self::UPLOADED),
            'sha256' => \hash('sha256', self::UPLOADED),
            'idempotencyKey' => 'fresh-' . $fresh,
            'retentionReason' => 'contract-execution',
            'legalBasis' => 'legitimate-interests',
        ];

        return match ($route) {
            'backoffice_bank_create', 'backoffice_bank_update' => [
                'name' => 'Fresh ' . $fresh, 'shortName' => 'FR' . $fresh,
            ],
            'backoffice_bank_account_create', 'backoffice_bank_account_update' => [
                'holderName' => 'Fresh ' . $fresh, 'iban' => self::iban(), 'currency' => 'EUR',
            ],
            'backoffice_bank_account_change_status' => ['status' => 'INACTIVE'],
            'backoffice_bank_account_iban_lookup', 'iam_switch_organization' => [],
            'backoffice_bank_account_evidence_attach' => ['kind' => 'ownership-certificate'],
            'backoffice_invitation_create' => ['email' => \strtolower($fresh) . '@erpify.test', 'roles' => ['VIEWER']],
            'backoffice_user_change_roles' => ['roles' => ['EDITOR'], ...$proof],
            'backoffice_user_change_status' => ['status' => 'SUSPENDED', ...$proof],
            'backoffice_user_erase', 'backoffice_user_remove', 'backoffice_user_reset_second_factor' => $proof,
            'documents_erase', 'documents_series_erase' => ['reason' => 'uploaded_in_error', ...$proof],
            'documents_rescan' => ['reason' => 'failure_investigated'],
            'documents_upload_declare', 'documents_version_declare' => $upload,
            default => throw new OutOfBoundsException(\sprintf(
                'The harness has no payload for "%s". Write the one its owner succeeds with.',
                $route,
            )),
        };
    }
}
