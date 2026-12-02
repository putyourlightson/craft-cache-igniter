<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\cacheigniter\services;

use Craft;
use craft\base\Component;
use craft\db\ActiveQuery;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use putyourlightson\cacheigniter\CacheIgniter;
use putyourlightson\cacheigniter\drivers\warmers\WarmUrlsException;
use putyourlightson\cacheigniter\jobs\WarmJob;
use putyourlightson\cacheigniter\records\UrlRecord;
use RuntimeException;
use yii\db\Expression;
use yii\log\Logger;
use yii\queue\Queue as BaseQueue;

class WarmService extends Component
{
    /**
     * @return int|null The number of URLs successfully warmed, or null if a queue worker encounters a busy lock.
     */
    public function warmPendingUrls(?callable $setProgressHandler = null, ?int $limit = null, ?BaseQueue $queue = null): ?int
    {
        return $this->warmPendingBatch($setProgressHandler, $limit, $queue)['warmed'] ?? null;
    }

    /**
     * Keeps work pending until the driver returns, while allowing new requests to arrive during warming.
     *
     * @return array{warmed: int, deferred: int, exhausted: int}|null
     */
    public function warmPendingBatch(?callable $setProgressHandler = null, ?int $limit = null, ?BaseQueue $queue = null): ?array
    {
        return $this->withLock('warming', function() use ($setProgressHandler, $limit, $queue) {
            $rows = $this->getWarmableUrlQuery()
                ->select(['id', 'url', 'revision', 'priority', 'attempts'])
                ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])
                ->limit($limit)
                ->asArray()
                ->all();
            if ($rows === []) {
                return ['warmed' => 0, 'deferred' => 0, 'exhausted' => 0];
            }

            try {
                CacheIgniter::$plugin->warmer->warmUrlsWithProgress(array_column($rows, 'url'), $setProgressHandler);
            } catch (WarmUrlsException $failure) {
                $failedUrls = array_fill_keys($failure->failedUrls, true);
                $failedRows = array_filter($rows, fn(array $row) => isset($failedUrls[$row['url']]));
                $rows = array_filter($rows, fn(array $row) => !isset($failedUrls[$row['url']]));
                [$deferred, $exhausted] = $this->completeBatch($rows, $failedRows, $failure, $queue ?? CacheIgniter::$plugin->queue);
                return [
                    'warmed' => count($rows),
                    'deferred' => $deferred,
                    'exhausted' => $exhausted,
                ];
            }

            $this->withPendingTransaction(fn() => $this->deleteCompletedUrls($rows));

            return ['warmed' => count($rows), 'deferred' => 0, 'exhausted' => 0];
        }, skipIfBusy: $queue !== null);
    }

    private function deleteCompletedUrls(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $condition = ['or'];
            foreach ($chunk as $row) {
                // A later request must survive completion of the revision being warmed.
                $condition[] = ['id' => $row['id'], 'revision' => $row['revision']];
            }
            UrlRecord::deleteAll($condition);
        }
    }

    /** @return array{int, int} The numbers of deferred and exhausted URLs. */
    private function completeBatch(array $completedRows, array $failedRows, WarmUrlsException $failure, BaseQueue $queue): array
    {
        [$deferred, $exhausted] = $this->withPendingTransaction(function() use ($completedRows, $failedRows, $failure, $queue) {
            $this->deleteCompletedUrls($completedRows);
            $db = Craft::$app->getDb();
            $maxAttempts = CacheIgniter::$plugin->settings->maxRetryAttempts;
            $now = time();
            $retryAt = $failure->retryAt;
            $unattemptedUrls = array_fill_keys($failure->deferredUrls, true);
            $retryPriorities = [];
            $deferred = 0;
            $exhausted = [];
            foreach ($failedRows as $row) {
                $condition = ['id' => $row['id'], 'revision' => $row['revision']];
                $attempted = !isset($unattemptedUrls[$row['url']]);
                $attempts = (int)$row['attempts'] + (int)$attempted;
                if ($attempted && $attempts >= $maxAttempts) {
                    if (UrlRecord::deleteAll($condition) > 0) {
                        $exhausted[] = $row['url'];
                    }
                    continue;
                }

                $delay = $retryAt !== null && $retryAt > $now
                    ? $retryAt - $now
                    : 30 * (2 ** max(0, min($attempts - 1, 4)));
                $updated = $db->createCommand()->update(UrlRecord::tableName(), [
                    'attempts' => $attempts,
                    'warmDate' => Db::prepareDateForDb($now + $delay),
                ], $condition, [], false)->execute();
                if ($updated > 0) {
                    $deferred++;
                    $priority = (int)$row['priority'];
                    $retryPriorities[$delay] = min($retryPriorities[$delay] ?? $priority, $priority);
                }
            }

            // If scheduling fails, roll back the URL changes so Craft can retry the batch.
            foreach ($retryPriorities as $delay => $priority) {
                if (Queue::push(new WarmJob(), $priority, $delay, queue: $queue) === null) {
                    throw new RuntimeException('Unable to schedule delayed Cache Igniter retries.');
                }
            }

            return [$deferred, $exhausted];
        });

        foreach ($exhausted as $url) {
            CacheIgniter::$plugin->log('Stopped retrying URL `{url}` after reaching the attempt limit.', ['url' => $url], Logger::LEVEL_ERROR);
        }

        return [$deferred, count($exhausted)];
    }

    public function getWarmableUrlCount(): int
    {
        return (int)$this->getWarmableUrlQuery()->count();
    }

    public function getWarmableUrlPriority(): ?int
    {
        $priority = $this->getWarmableUrlQuery()->min('priority');

        return $priority === null || $priority === false ? null : (int)$priority;
    }

    /**
     * @param string[] $urls
     */
    public function warmUrls(array $urls, ?callable $setProgressHandler = null, bool $immediate = true): void
    {
        if ($setProgressHandler !== null) {
            CacheIgniter::$plugin->warmer->warmUrlsWithProgress(array_values(array_unique($urls)), $setProgressHandler);
        } else {
            $this->prepareUrlsForWarming($urls, $immediate);
        }
    }

    /**
     * Hashes preserve complete, case-sensitive URLs without database index length restrictions.
     *
     * @param string[] $urls
     */
    private function prepareUrlsForWarming(array $urls, bool $immediate): void
    {
        $urlsByHash = [];
        foreach ($urls as $url) {
            if (strlen($url) <= CacheIgniter::$plugin->settings->maxUrlLength) {
                $urlsByHash[md5($url)] ??= $url;
            }
        }
        if ($urlsByHash === []) {
            return;
        }

        $settings = CacheIgniter::$plugin->settings;
        $refreshDelay = $immediate ? 0 : $settings->refreshDelay;
        $warmDate = Db::prepareDateForDb(DateTimeHelper::toDateTime(strtotime('+' . $refreshDelay . ' seconds')));
        $priority = $settings->warmJobPriority;
        $revision = StringHelper::UUID();
        $db = Craft::$app->getDb();

        foreach (array_chunk($urlsByHash, 500, true) as $chunk) {
            $this->withPendingTransaction(function() use ($chunk, $warmDate, $priority, $revision, $db) {
                $existingHashes = UrlRecord::find()
                    ->select('urlHash')
                    ->where(['urlHash' => array_keys($chunk)])
                    ->column();
                if ($existingHashes !== []) {
                    $db->createCommand()->update(UrlRecord::tableName(), [
                        'warmDate' => $warmDate,
                        'priority' => new Expression('LEAST([[priority]], :priority)', [':priority' => $priority]),
                        'revision' => $revision,
                        'attempts' => 0,
                    ], ['urlHash' => $existingHashes], [], false)->execute();
                }

                $existingHashSet = array_fill_keys($existingHashes, true);
                $newRows = [];
                foreach ($chunk as $hash => $url) {
                    if (!isset($existingHashSet[$hash])) {
                        $newRows[] = [$hash, $url, $warmDate, $priority, $revision];
                    }
                }
                if ($newRows !== []) {
                    $db->createCommand()->batchInsert(UrlRecord::tableName(), ['urlHash', 'url', 'warmDate', 'priority', 'revision'], $newRows)->execute();
                }
            });
        }

        Queue::push(
            job: new WarmJob(),
            priority: $priority,
            delay: $refreshDelay,
            queue: CacheIgniter::$plugin->queue,
        );
    }

    private function getWarmableUrlQuery(): ActiveQuery
    {
        return UrlRecord::find()
            ->where(['<=', 'warmDate', Db::prepareDateForDb('now')]);
    }

    /**
     * Serialises enqueueing and completion so workers cannot remove newly requested work.
     */
    private function withPendingTransaction(callable $callback): mixed
    {
        return $this->withLock('pending', fn() => Craft::$app->getDb()->transaction($callback));
    }

    /**
     * Queue workers and the pending-URL console command must not warm the same batch concurrently.
     */
    private function withLock(string $name, callable $callback, bool $skipIfBusy = false): mixed
    {
        $mutex = Craft::$app->getMutex();
        $lock = 'cache-igniter-' . $name;
        if (!$mutex->acquire($lock, $skipIfBusy ? 0 : CacheIgniter::$plugin->settings->mutexTimeout)) {
            if ($skipIfBusy) {
                return null;
            }
            throw new RuntimeException('Unable to lock pending Cache Igniter ' . $name . ' work.');
        }

        try {
            return $callback();
        } finally {
            $mutex->release($lock);
        }
    }
}
