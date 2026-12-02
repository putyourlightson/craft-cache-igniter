<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\cacheigniter\jobs;

use Craft;
use craft\helpers\Queue as QueueHelper;
use craft\queue\BaseJob;
use putyourlightson\cacheigniter\CacheIgniter;
use yii\queue\Queue;
use yii\queue\RetryableJobInterface;

class WarmJob extends BaseJob implements RetryableJobInterface
{
    private Queue $queue;

    /**
     * @inheritdoc
     */
    public function getTtr(): int
    {
        return CacheIgniter::$plugin->queue->ttr;
    }

    /**
     * @inheritdoc
     */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < CacheIgniter::$plugin->settings->maxRetryAttempts;
    }

    public function execute($queue): void
    {
        $this->queue = $queue;
        $processedCount = CacheIgniter::$plugin->warm->warmPendingUrls([$this, 'setProgressHandler'], CacheIgniter::$plugin->settings->warmJobBatchSize, $queue);

        $priority = CacheIgniter::$plugin->warm->getWarmableUrlPriority();
        if ($priority !== null) {
            // Leave a replacement if another reservation releases the lock holder’s job before it fails.
            $delay = $processedCount === null ? 1 : 0;
            $nextJob = new self([
                'description' => $this->description,
            ]);
            QueueHelper::push($nextJob, $priority - 1, $delay, $this->getTtr(), $queue);
        }
    }

    public function setProgressHandler(int $count, int $total, string $label): void
    {
        $progress = $total > 0 ? min($count / $total, 0.99) : 0;
        if ($total > 0 && $count === $total) {
            $label = Craft::t('cache-igniter', 'Attempted {count} of {total} URLs', ['count' => $count, 'total' => $total]);
        }

        $this->setProgress($this->queue, $progress, $label);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): string
    {
        return Craft::t('cache-igniter', 'Warming cached URLs');
    }
}
