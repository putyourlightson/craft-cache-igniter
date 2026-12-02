<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\queue\BaseJob;
use craft\queue\Queue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use putyourlightson\cacheigniter\CacheIgniter;
use putyourlightson\cacheigniter\console\controllers\WarmController;
use putyourlightson\cacheigniter\drivers\warmers\BaseWarmer;
use putyourlightson\cacheigniter\drivers\warmers\GlobalPingWarmer;
use putyourlightson\cacheigniter\jobs\WarmJob;
use putyourlightson\cacheigniter\records\UrlRecord;
use yii\console\ExitCode;

class UnrelatedQueueJob extends BaseJob
{
    public static bool $executed = false;

    public function execute($queue): void
    {
        self::$executed = true;
    }
}

beforeEach(function() {
    $this->transaction = Craft::$app->getDb()->beginTransaction();
    $this->settings = CacheIgniter::$plugin->settings->getAttributes();
    $this->originalQueue = CacheIgniter::$plugin->queue;
    $this->originalWarmer = CacheIgniter::$plugin->get('warmer');
    $this->queue = new Queue(['channel' => 'igniter-test-' . bin2hex(random_bytes(6))]);
    CacheIgniter::$plugin->queue = $this->queue;
    CacheIgniter::$plugin->settings->warmJobBatchSize = 2;
    CacheIgniter::$plugin->settings->warmJobPriority = 110;
    $this->warmer = new class() extends BaseWarmer {
        public array $batches = [];
        public ?Closure $onWarm = null;
        public bool $fail = false;

        public function warmUrlsWithProgress(array $urls, ?callable $setProgressHandler = null): void
        {
            $this->batches[] = $urls;
            if ($this->onWarm !== null) {
                ($this->onWarm)($urls);
            }
            if ($this->fail) {
                throw new RuntimeException('Warming failed.');
            }
            if ($setProgressHandler !== null) {
                $setProgressHandler(count($urls), count($urls), 'Warmed URLs');
            }
        }
    };
    CacheIgniter::$plugin->set('warmer', $this->warmer);
    UrlRecord::deleteAll();
    $this->urls = ['https://example.com/a', 'https://example.com/b', 'https://example.com/c'];
    $this->drain = function() {
        $errors = [];
        $this->queue->on(Queue::EVENT_AFTER_ERROR, function($event) use (&$errors) {
            $errors[] = $event->error->getMessage();
        });
        for ($i = 0; $i < 30 && $this->queue->executeJob(); $i++) {
            expect($errors)->toBe([]);
        }
        expect($i)->toBeLessThan(30);
    };
});

afterEach(function() {
    $this->transaction->rollBack();
    CacheIgniter::$plugin->set('warmer', $this->originalWarmer);
    CacheIgniter::$plugin->queue = $this->originalQueue;
    CacheIgniter::$plugin->settings->setAttributes($this->settings, false);
});

test('Overlapping warm requests process every pending URL once across batches', function() {
    [$a, $b, $c] = $this->urls;
    CacheIgniter::$plugin->warm->warmUrls([$a, $b]);
    CacheIgniter::$plugin->warm->warmUrls([$b, $c, $a]);
    expect(CacheIgniter::$plugin->warm->getWarmableUrlCount())->toBe(3);

    ($this->drain)();

    expect($this->warmer->batches)->toBe([[$a, $b], [$c]])
        ->and(CacheIgniter::$plugin->warm->getWarmableUrlCount())->toBe(0);
});

test('Completing a batch leaves URLs outside its limit pending', function() {
    CacheIgniter::$plugin->warm->warmUrls($this->urls);
    expect(CacheIgniter::$plugin->warm->warmPendingUrls(limit: 2))->toBe(2)
        ->and(UrlRecord::find()->select('url')->column())->toBe([$this->urls[2]]);
});

test('Overlapping warm reservations defer without losing pending work', function(bool $sameJob, bool $failLockHolder) {
    $queue = $this->queue;
    $competingQueue = new Queue(['channel' => $queue->channel]);
    $jobs = fn() => (new Query())->from($queue->tableName)->where(['channel' => $queue->channel]);
    $errors = [];
    foreach ([$queue, $competingQueue] as $worker) {
        $worker->on(Queue::EVENT_AFTER_ERROR, function($event) use (&$errors) {
            $errors[] = $event->error->getMessage();
        });
    }

    CacheIgniter::$plugin->warm->warmUrls($this->urls);
    $firstId = (string)$jobs()->select('id')->scalar();
    $secondId = $sameJob ? $firstId : $queue->push(new WarmJob());

    $this->warmer->onWarm = function() use ($queue, $competingQueue, $jobs, $firstId, $secondId, $sameJob, $failLockHolder, &$errors) {
        $this->warmer->onWarm = null;
        if ($sameJob) {
            Db::update($queue->tableName, ['timeUpdated' => time() - (new WarmJob())->getTtr() - 1], ['id' => $firstId]);
        }

        expect($competingQueue->executeJob($secondId))->toBeTrue()
            ->and($errors)->toBe([])
            ->and($jobs()->andWhere(['not in', 'id', array_unique([$firstId, $secondId])])->select('delay')->column())->toEqual([1])
            ->and($this->warmer->batches)->toBe([array_slice($this->urls, 0, 2)]);

        if ($failLockHolder) {
            throw new RuntimeException('Warming failed after re-reservation.');
        }
    };

    expect($queue->executeJob($firstId))->toBeTrue()
        ->and($errors)->toBe($failLockHolder ? ['Warming failed after re-reservation.'] : []);
    Db::update($queue->tableName, ['timePushed' => 0], ['channel' => $queue->channel]);
    ($this->drain)();

    [$a, $b, $c] = $this->urls;
    expect($this->warmer->batches)->toBe($failLockHolder ? [[$a, $b], [$a, $b], [$c]] : [[$a, $b], [$c]])
        ->and($jobs()->exists())->toBeFalse()
        ->and(UrlRecord::find()->exists())->toBeFalse();
})->with([
    'distinct jobs' => [false, false],
    'the same job reserved twice' => [true, false],
    'the lock holder fails after re-reservation' => [true, true],
]);

test('URL hashes distinguish case, accents and long suffixes', function() {
    $baseUrl = 'https://example.com/';
    $prefix = $baseUrl . str_repeat('a', CacheIgniter::$plugin->settings->maxUrlLength - strlen($baseUrl) - 1);
    $urls = ['https://example.com/page', 'https://example.com/Page', 'https://example.com/páge', $prefix . 'a', $prefix . 'b'];
    CacheIgniter::$plugin->warm->warmUrls(array_merge($urls, $urls));
    expect(UrlRecord::find()->count())->toEqual(5)
        ->and(UrlRecord::find()->select('urlHash')->orderBy('id')->column())->toBe(array_map('md5', $urls));
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect($this->warmer->batches)->toBe([$urls]);
});

test('New requests made during warming survive completion of the older revision', function() {
    $url = $this->urls[0];
    CacheIgniter::$plugin->warm->warmUrls([$url]);
    $this->warmer->onWarm = function() use ($url) {
        expect(UrlRecord::find()->count())->toEqual(1);
        CacheIgniter::$plugin->warm->warmUrls([$url]);
        $this->warmer->onWarm = null;
    };
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect(UrlRecord::find()->count())->toEqual(1);
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect($this->warmer->batches)->toBe([[$url], [$url]])
        ->and(UrlRecord::find()->count())->toEqual(0);
});

test('An exception leaves the batch pending for retry', function() {
    CacheIgniter::$plugin->warm->warmUrls($this->urls);
    $this->warmer->fail = true;
    expect(fn() => CacheIgniter::$plugin->warm->warmPendingUrls(limit: 2))->toThrow(RuntimeException::class)
        ->and(UrlRecord::find()->count())->toEqual(3);
    $this->warmer->fail = false;
    expect(CacheIgniter::$plugin->warm->warmPendingUrls())->toBe(3)
        ->and(UrlRecord::find()->count())->toEqual(0);
});

test('A partial Globalping 429 leaves the queue free and retries only the failed URL when due', function() {
    [$firstUrl, $secondUrl] = $this->urls;
    $accepted = new Response(202, ['X-RateLimit-Remaining' => '100']);
    $responses = new MockHandler([$accepted, new Response(429, ['Retry-After' => '120']), $accepted]);
    $requests = [];
    $handler = HandlerStack::create($responses);
    $handler->push(Middleware::history($requests));
    $warmer = new GlobalPingWarmer();
    $warmer->client = new Client(['handler' => $handler]);
    CacheIgniter::$plugin->set('warmer', $warmer);
    CacheIgniter::$plugin->warm->warmUrls([$firstUrl, $secondUrl]);
    $warmJobId = $this->queue->getJobInfo()[0]['id'];
    $warmProgress = null;
    $this->queue->on(Queue::EVENT_AFTER_EXEC, function($event) use ($warmJobId, &$warmProgress) {
        if ($event->id === $warmJobId) {
            $warmProgress = $this->queue->getJobInfo()[0]['progress'];
        }
    });
    UnrelatedQueueJob::$executed = false;
    $this->queue->priority(200)->push(new UnrelatedQueueJob());

    expect($this->queue->executeJob())->toBeTrue()
        ->and($warmProgress)->toBe(99)
        ->and($this->queue->isDone($warmJobId))->toBeTrue()
        ->and($this->queue->getHasReservedJobs())->toBeFalse()
        ->and(UnrelatedQueueJob::$executed)->toBeFalse();

    expect(UrlRecord::find()->select('url')->column())->toBe([$secondUrl])
        ->and(CacheIgniter::$plugin->warm->getWarmableUrlCount())->toBe(0)
        ->and($responses->count())->toBe(1);

    expect($this->queue->executeJob())->toBeTrue()
        ->and(UnrelatedQueueJob::$executed)->toBeTrue()
        ->and($this->queue->executeJob())->toBeFalse();

    $jobs = $this->queue->getJobInfo();
    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]['delay'])->toBeGreaterThan(110)
        ->and($jobs[0]['progress'])->toBe(0);
    $db = Craft::$app->getDb();
    $db->createCommand()->update(UrlRecord::tableName(), ['warmDate' => Db::prepareDateForDb('-1 second')])->execute();
    $db->createCommand()->update($this->queue->tableName, ['timePushed' => time() - 121], ['id' => $jobs[0]['id']])->execute();
    // Simulate a worker picking up the retry after the rate-limit window.
    $retryWarmer = new GlobalPingWarmer();
    $retryWarmer->client = $warmer->client;
    CacheIgniter::$plugin->set('warmer', $retryWarmer);

    expect($this->queue->executeJob())->toBeTrue()
        ->and(UrlRecord::find()->count())->toEqual(0)
        ->and($this->queue->getJobInfo())->toBe([])
        ->and(array_map(
            fn(array $request) => json_decode((string)$request['request']->getBody(), true)['measurementOptions']['request']['path'],
            $requests,
        ))->toBe(['/a', '/b', '/b']);
});

test('A URL that reaches its attempt limit releases the job without scheduling another retry', function() {
    $url = $this->urls[0];
    CacheIgniter::$plugin->settings->maxRetryAttempts = 2;
    $warmer = new GlobalPingWarmer();
    $responses = new MockHandler([new Response(429)]);
    $warmer->client = new Client(['handler' => HandlerStack::create($responses)]);
    CacheIgniter::$plugin->set('warmer', $warmer);
    CacheIgniter::$plugin->warm->warmUrls([$url]);
    Craft::$app->getDb()->createCommand()->update(UrlRecord::tableName(), ['attempts' => 1])->execute();

    expect($this->queue->executeJob())->toBeTrue()
        ->and($responses->count())->toBe(0)
        ->and(UrlRecord::find()->count())->toEqual(0)
        ->and($this->queue->getJobInfo())->toBe([]);
});

test('The console reports the batch outcome and skips rate-limited URLs without counting attempts', function() {
    [, $secondUrl, $thirdUrl] = $this->urls;
    CacheIgniter::$plugin->settings->maxRetryAttempts = 2;
    $accepted = new Response(202, ['X-RateLimit-Remaining' => '100']);
    $responses = new MockHandler([$accepted, new Response(429, ['Retry-After' => '120']), $accepted]);
    $requests = [];
    $handler = HandlerStack::create($responses);
    $handler->push(Middleware::history($requests));
    $warmer = new GlobalPingWarmer();
    $warmer->client = new Client(['handler' => $handler]);
    CacheIgniter::$plugin->set('warmer', $warmer);
    CacheIgniter::$plugin->warm->warmUrls($this->urls);
    Db::update(UrlRecord::tableName(), ['attempts' => 1], ['url' => [$secondUrl, $thirdUrl]]);

    $controller = new class('warm', Craft::$app) extends WarmController {
        public string $output = '';

        public function stdout($string)
        {
            $this->output .= $string;
        }
    };
    $exitCode = $controller->actionPendingUrls();
    $pending = UrlRecord::find()->asArray()->one();
    expect($exitCode)->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($controller->output)->toContain('URLs warmed: 1. Retries scheduled: 1. Attempt limit reached: 1.')
        ->and($requests)->toHaveCount(2)
        ->and(UrlRecord::find()->count())->toEqual(1)
        ->and($pending['url'])->toBe($thirdUrl)
        ->and((int)$pending['attempts'])->toBe(1)
        ->and(CacheIgniter::$plugin->warm->getWarmableUrlCount())->toBe(0);

    Db::update(UrlRecord::tableName(), ['warmDate' => Db::prepareDateForDb('-1 second')]);
    Db::update($this->queue->tableName, ['timePushed' => time() - 121], ['channel' => $this->queue->channel]);
    $retryWarmer = new GlobalPingWarmer();
    $retryWarmer->client = $warmer->client;
    CacheIgniter::$plugin->set('warmer', $retryWarmer);
    ($this->drain)();
    expect($requests)->toHaveCount(3)
        ->and(json_decode((string)$requests[2]['request']->getBody(), true)['measurementOptions']['request']['path'])->toBe('/c')
        ->and(UrlRecord::find()->count())->toEqual(0);
});

test('Repeated requests promote priority without demoting existing work', function() {
    [$a, $b, $c] = $this->urls;
    CacheIgniter::$plugin->settings->warmJobPriority = 100;
    CacheIgniter::$plugin->warm->warmUrls([$a, $b]);
    CacheIgniter::$plugin->settings->warmJobPriority = 10;
    CacheIgniter::$plugin->warm->warmUrls([$c, $a]);
    CacheIgniter::$plugin->settings->warmJobPriority = 200;
    CacheIgniter::$plugin->warm->warmUrls([$a]);
    expect(CacheIgniter::$plugin->warm->getWarmableUrlPriority())->toBe(10);
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect($this->warmer->batches)->toBe([[$a, $c, $b]]);
});

test('Delayed requests remain pending until due and preserve the refresh delay during warming', function() {
    $url = $this->urls[0];
    CacheIgniter::$plugin->settings->refreshDelay = 30;
    CacheIgniter::$plugin->warm->warmUrls([$url], immediate: false);
    expect(CacheIgniter::$plugin->warm->warmPendingUrls())->toBe(0)
        ->and(UrlRecord::find()->count())->toEqual(1);
    Craft::$app->getDb()->createCommand()->update(UrlRecord::tableName(), ['warmDate' => Db::prepareDateForDb('-1 second')])->execute();
    $this->warmer->onWarm = function() use ($url) {
        CacheIgniter::$plugin->warm->warmUrls([$url], immediate: false);
    };
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect(UrlRecord::find()->count())->toEqual(1)
        ->and(CacheIgniter::$plugin->warm->getWarmableUrlCount())->toBe(0);
});

test('Warm continuations retain their descriptions and run at higher priority', function(?string $description) {
    CacheIgniter::$plugin->warm->warmUrls($this->urls);
    $job = new WarmJob(['description' => $description]);
    $expectedDescription = $description ?? 'Warming cached URLs';
    expect($job->getDescription())->toBe($expectedDescription);
    $id = $this->queue->push($job);
    $this->queue->executeJob($id);
    $jobs = $this->queue->getJobInfo();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]['description'])->toBe($expectedDescription)
        ->and((int)$this->queue->getJobDetails($jobs[0]['id'])['Priority'])->toBe(109);
})->with([[null], ['Custom warming job']]);

test('Immediate warming deduplicates its input and leaves pending work intact', function() {
    $url = $this->urls[0];
    CacheIgniter::$plugin->warm->warmUrls([$url]);
    CacheIgniter::$plugin->warm->warmUrls([$url, $url], fn() => null);
    expect($this->warmer->batches)->toBe([[$url]])
        ->and(UrlRecord::find()->count())->toEqual(1);
});

test('Empty or oversized requests do not create empty jobs', function() {
    CacheIgniter::$plugin->warm->warmUrls([]);
    CacheIgniter::$plugin->warm->warmUrls(['https://example.com/' . str_repeat('a', CacheIgniter::$plugin->settings->maxUrlLength)]);
    expect(UrlRecord::find()->count())->toEqual(0)
        ->and($this->queue->getJobInfo())->toBe([]);
});

test('Large requests enqueue in bounded chunks without losing URLs', function() {
    $urls = array_map(fn($id) => 'https://example.com/' . $id, range(1, 1001));
    CacheIgniter::$plugin->warm->warmUrls($urls);
    expect(UrlRecord::find()->count())->toEqual(1001);
    CacheIgniter::$plugin->warm->warmPendingUrls();
    expect($this->warmer->batches)->toBe([$urls])
        ->and(UrlRecord::find()->count())->toEqual(0);
});

test('Warm job retries respect the configured attempt limit', function() {
    CacheIgniter::$plugin->settings->maxRetryAttempts = 3;
    $job = new WarmJob();
    expect($job->canRetry(1, new RuntimeException()))->toBeTrue()
        ->and($job->canRetry(3, new RuntimeException()))->toBeFalse();
});
