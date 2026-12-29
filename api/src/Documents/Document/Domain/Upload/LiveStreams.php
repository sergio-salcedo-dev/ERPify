<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Upload;

use Erpify\Documents\Document\Domain\UploadLimits;

/**
 * The uploads streaming at one instant, as an upload about to start sees them: its person's and the installation's, in
 * every organization, and those of its own organization.
 */
final readonly class LiveStreams
{
    public function __construct(
        public int $ofPerson,
        public int $ofOrganization,
        public int $ofInstallation,
    ) {
    }

    /** Whether one more may start. Which of the caps refuses is for nobody to be told: two of them count strangers. */
    public function haveRoom(): bool
    {
        return $this->ofPerson < UploadLimits::MAX_STREAMING_PER_ACTOR
            && $this->ofOrganization < UploadLimits::MAX_STREAMING_PER_ORGANIZATION
            && $this->ofInstallation < UploadLimits::MAX_STREAMING_GLOBAL;
    }
}
