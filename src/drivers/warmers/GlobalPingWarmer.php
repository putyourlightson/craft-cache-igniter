<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\cacheigniter\drivers\warmers;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use putyourlightson\cacheigniter\CacheIgniter;
use yii\log\Logger;

/**
 * @property-read string|null $rateLimitDescription
 * @property-read string|null $settingsHtml
 */
class GlobalPingWarmer extends BaseWarmer
{
    /**
     * @const string
     */
    public const API_ENDPOINT = 'https://api.globalping.io/v1/measurements';

    /**
     * Locations to warm.
     *
     * @var array<int, string>|array<int, array<int, string>>
     */
    public array $locations = [
        'US West',
        'US East',
        'Brazil',
        'Germany',
        'Australia',
    ];

    public ?string $apiAccessToken = null;

    private int $rateLimitedUntil = 0;

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('cache-igniter', 'GlobalPing Warmer (via a globally distributed network)');
    }

    /**
     * Guzzle client that can be memoized and mocked.
     */
    public ?Client $client = null;

    /**
     * @inheritdoc
     */
    public function warmUrl(string $url): bool
    {
        if (UrlHelper::isAbsoluteUrl($url) === false) {
            return false;
        }

        if (time() < $this->rateLimitedUntil) {
            CacheIgniter::$plugin->log('Unable to warm URL `{url}`. GlobalPing API rate limit has been exceeded.', ['url' => $url], Logger::LEVEL_ERROR);

            return false;
        }

        $response = $this->sendRequest($url);
        if ($response === null) {
            return false;
        }

        $rateLimit = $this->getRateLimitFromResponse($response);

        if (isset($rateLimit['remaining']) && $rateLimit['remaining'] < count($this->locations)) {
            $this->rateLimitedUntil = time() + (int)($rateLimit['reset'] ?? 0);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function getRateLimitDescription(): ?string
    {
        // Hard-code a live URL so the API doesn’t respond with an error.
        $url = 'https://putyourlightson.com/';

        // Limit location to the first one.
        $location = $this->locations[0] ?? 'US';

        $response = $this->sendRequest($url, [$location]);
        if ($response === null) {
            return null;
        }

        $rateLimit = $this->getRateLimitFromResponse($response);
        $rateLimit['minutes'] = floor($rateLimit['reset'] / 60);
        $rateLimit['seconds'] = $rateLimit['reset'] % 60;

        return Craft::t('cache-igniter', '{remaining} requests remaining of {limit}. This limit will reset in {minutes} minutes and {seconds} seconds.', $rateLimit);
    }

    /**
     * @inheritdoc
     */
    public function getSettingsHtml(): ?string
    {
        return $this->settingsHtml(false);
    }

    /**
     * @inheritdoc
     */
    public function getReadOnlySettingsHtml(): ?string
    {
        return $this->settingsHtml(true);
    }

    private function settingsHtml(bool $readOnly): string
    {
        return Craft::$app->getView()->renderTemplate('cache-igniter/_drivers/warmers/globalping/settings', [
            'warmer' => $this,
            'readOnly' => $readOnly,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function getSettings(): array
    {
        $settings = parent::getSettings();

        // Convert locations to a nested array for the editable table field.
        foreach ($settings['locations'] as &$location) {
            if (is_string($location)) {
                $location = [$location];
            }
        }

        return $settings;
    }

    protected function getRetryAt(): ?int
    {
        return $this->rateLimitedUntil > time() ? $this->rateLimitedUntil : null;
    }

    private function getClient(): Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        // https://globalping.io/docs/api.globalping.io
        $config = [
            'base_uri' => self::API_ENDPOINT,
            'headers' => [
                'Accept-Encoding' => 'br',
                'Content-Type' => 'application/json',
                'User-Agent' => 'CacheIgniter/1 (https://putyourlightson.com/plugins/cache-igniter)',
            ],
            'connect_timeout' => 10,
        ];

        $apiAccessToken = App::parseEnv($this->apiAccessToken);
        if ($apiAccessToken) {
            $config['headers']['Authorization'] = 'Bearer ' . App::parseEnv($apiAccessToken);
        }

        $this->client = Craft::createGuzzleClient($config);

        return $this->client;
    }

    private function sendRequest(string $url, array $locations = []): ?Response
    {
        $client = $this->getClient();

        try {
            /** @var Response $response */
            $response = $client->post('', $this->getRequestBody($url, $locations));
        } catch (TransferException $exception) {
            $response = $exception instanceof RequestException ? $exception->getResponse() : null;
            if ($response?->getStatusCode() === 429) {
                $retryAfter = $response->getHeaderLine('Retry-After');
                $now = time();
                $retryAt = ctype_digit($retryAfter) ? $now + (int)$retryAfter : strtotime($retryAfter);
                $rateLimit = $this->getRateLimitFromResponse($response);
                $this->rateLimitedUntil = max($this->rateLimitedUntil, (int)$retryAt, $now + (int)($rateLimit['reset'] ?? 0));
            }
            CacheIgniter::$plugin->log($exception->getMessage(), [], Logger::LEVEL_ERROR);

            return null;
        }

        return $response;
    }

    private function getRequestBody(string $url, array $locations = []): array
    {
        if (empty($locations)) {
            $locations = $this->locations;
        }

        foreach ($locations as $key => $location) {
            $location = is_array($location) ? ($location[0] ?? null) : $location;
            if (!empty($location)) {
                $locations[$key] = [
                    'magic' => $location,
                ];
            }
        }

        $host = parse_url($url, PHP_URL_HOST);
        $queryString = parse_url($url, PHP_URL_QUERY);
        $path = parse_url($url, PHP_URL_PATH);
        $path .= $queryString ? '?' . $queryString : '';

        // https://globalping.io/docs/api.globalping.io
        return [
            'body' => json_encode([
                'type' => 'http',
                'target' => $host,
                'measurementOptions' => [
                    'request' => [
                        'path' => $path,
                    ],
                ],
                'limit' => count($locations),
                'locations' => $locations,
            ]),
        ];
    }

    private function getRateLimitFromResponse(ResponseInterface $response): array
    {
        $rateLimit = [];

        foreach ($response->getHeaders() as $key => $value) {
            $prefix = 'x-ratelimit-';
            $key = strtolower($key);
            if (str_starts_with($key, $prefix)) {
                $rateLimit[substr($key, strlen($prefix))] = $value[0] ?? $value;
            }
        }

        return $rateLimit;
    }
}
