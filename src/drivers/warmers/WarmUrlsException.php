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
     */
    public function __construct(public readonly array $failedUrls)
    {
        parent::__construct(sprintf('Warming failed for %d URL(s).', count($failedUrls)));
    }
}
