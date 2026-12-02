# Release Notes for Cache Igniter

## 2.2.1 - 2026-12-02

> [!NOTE]
> All pending Cache Igniter queue jobs must complete before updating.

- Failed URLs are now retried after a delay, leaving the queue free to process other jobs. When Globalping reports a rate limit, retries wait until the limit resets.
- Fixed a bug in which overlapping warming jobs could fail when multiple queue workers were running.
- Removed batch numbers from warming job descriptions.

## 2.2.0 - 2026-11-30

> [!NOTE]
> All pending Cache Igniter queue jobs must complete before updating.
> Custom integrations that manage warming jobs or pending URLs may need updating.

- Cache Igniter now requires Craft CMS 5.6.0 or later.
- Cache Igniter settings can now be viewed when administrative changes are disabled.
- Warming jobs now retry only the URLs that failed.
- Improved deduplication of URLs waiting to be warmed.
- Improved reliability when warming requests overlap or queue jobs fail.
- Improved coordination between queued and console warming.
- Increased the default maximum URL length to 2048 characters.
- Fixed a bug in which URLs differing only by case could be treated as the same URL.
- Fixed a bug in which URLs could be skipped when warming multiple batches.

## 2.1.0 - 2026-01-31

- Added an API access token setting to the Globalping warmer that makes it possible to increase rate limits ([#6](https://github.com/putyourlightson/craft-cache-igniter/issues/6)).

## 2.0.0 - 2024-04-08

- Added compatibility with Craft 5.
