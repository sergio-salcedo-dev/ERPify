<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Controller;

use Erpify\Backoffice\Audit\Application\Export\ExportAuditTimeline;
use Erpify\Backoffice\Audit\Application\Http\AuditExportQuery;
use Erpify\Backoffice\Audit\Infrastructure\Security\AuditExportThrottle;
use Erpify\Shared\Access\Infrastructure\Caller;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Http\Infrastructure\SameOriginFetch;
use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `GET /api/v1/backoffice/audit/timeline/export` — every entry the timeline's filters match, as one CSV file.
 *
 * It takes the timeline's own query and permission. The pagination parameters are accepted and ignored: a file has no
 * pages. Every refusal precedes the first byte ({@see ExportAuditTimeline}); after it, only a body shorter than its
 * `Content-Length` can tell the client something broke. `no-transform` is what keeps that header: the edge drops it
 * from a response it compresses.
 *
 * The transfer goes at the client's pace on a worker thread. The edge holds the client to a minimum one
 * (`write_timeout` on `@auditExport` in `api/frankenphp/Caddyfile`), because nothing in PHP can: a blocked `flush()`
 * returns to no code.
 *
 * `_audit_canonical` tells the generic access-log hook to yield to the row the use case writes.
 */
#[Route(
    '/audit/timeline/export',
    name: 'backoffice_audit_timeline_export',
    defaults: ['_audit_canonical' => true],
    methods: ['GET'],
)]
#[IsGranted('auditTrail.read')]
final readonly class AuditTimelineExportController
{
    public function __construct(
        private ExportAuditTimeline $exportAuditTimeline,
        private AuditExportThrottle $throttle,
        private Caller $caller,
        private Clock $clock,
    ) {
    }

    public function __invoke(
        Request $request,
        #[MapQueryString]
        SearchQuery $query = new SearchQuery(),
        #[MapQueryString]
        AuditExportQuery $format = new AuditExportQuery(),
    ): StreamedResponse {
        // The router pairs a GET route with HEAD, which would record an export that delivered nothing.
        if ($request->isMethod(Request::METHOD_HEAD)) {
            throw new MethodNotAllowedHttpException([Request::METHOD_GET]);
        }

        SameOriginFetch::ensure($request);
        $userId = $this->caller->userId();
        $this->throttle->spend($userId, $request);

        // The transfer writes nothing to the session: held, its lock would block the caller's other requests.
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $criteria = $query->toCriteria();
        $export = $this->exportAuditTimeline->open(
            new SearchCriteria(
                filters: $criteria->filters,
                sort: $criteria->sort,
                direction: $criteria->direction,
            ),
            $format->separator,
            $userId,
        );

        return new StreamedResponse(
            static function () use ($export): void {
                $export->sendTo(static function (string $bytes): void {
                    echo $bytes;
                    \flush();
                });
            },
            headers: [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Length' => (string) $export->sizeBytes,
                'Content-Disposition' => \sprintf(
                    'attachment; filename="audit-trail-%s.csv"',
                    $this->clock->now()->format('Y-m-d'),
                ),
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                'Cross-Origin-Resource-Policy' => 'same-origin',
                'Cache-Control' => 'no-store, no-transform',
            ],
        );
    }
}
