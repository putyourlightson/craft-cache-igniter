<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\cacheigniter\drivers\warmers;

use RuntimeException;

class WarmUrlsException extends RuntimeException
{
    /**
     * @param string[] $failedUrls
     * @param string[] $deferredUrls URLs skipped before any request was sent.
     */
    public function __construct(
        public readonly array $failedUrls,
        public readonly ?int $retryAt = null,
        public readonly array $deferredUrls = [],
    )
    {
        parent::__construct(sprintf('Warming failed for %d URL(s).', count($failedUrls)));
    }
}
