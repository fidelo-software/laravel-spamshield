# Spam detection

## Installation

Install the package via composer

```bash
composer require "fidelo-software/laravel-spamshield:3.0.*"
```

## 3.0.0 upgrade notes

This release adds Illuminate 13 support and drops Illuminate 9–11 and PHP versions below 8.3.
Existing `2.*` and `2.2.*` constraints stay on v2. Switch to `3.0.*` when deploying the application update.

Existing three-argument calls use classic detection. Link field selection, blacklist comparison,
honeypot zero handling, the ban threshold and the default cache keys retain 2.2.1 semantics.
Hidden inputs no longer use autofocus. Review the IP resolution change below before deploying behind a proxy.

## Compatibility

Requires PHP `^8.3` with Illuminate 12 or 13.
Run `composer install`, `composer test`, `composer analyse` and `composer style`.
CI checks PHP 8.3, 8.4 and 8.5 against each supported Illuminate major.

## Basic usage
Pass an Illuminate cache store, a form implementing `FideloSoftware\Spam\Contracts\Form`
and an Illuminate request. The PSR logger is optional.
```php
$spamshield = new \FideloSoftware\Spam\SpamShield(
    [
        new \FideloSoftware\Spam\Strategies\HoneypotStrategy(3),
        new \FideloSoftware\Spam\Strategies\TimestampStrategy($store, 5),
        new \FideloSoftware\Spam\Strategies\LinkStrategy(0, ['*']),
        new \FideloSoftware\Spam\Strategies\ValueBlacklistStrategy(['name' => ['John Doe']]),
    ], 
    $store,
    $logger // optional
);
```

Start all strategies onload processes when form is initializing
```php
// Form initialization 
$spamshield->onload($form, $request);
```

Include all html parts of defined strategies in your form rendering process
```php
// Form rendering
echo $spamshield->html($form);
```

Execute all strategies on form submit to check for spam
```php
// Submit
try {
    $spamshield->detect($form, $request);
} catch(\FideloSoftware\Spam\Exceptions\BannedException $e) {
    throw $e;
} catch(\FideloSoftware\Spam\Exceptions\SpamDetectionException $e) {
    throw $e;
}
```
## Check user request globally
```php
// Check if user is globally banned after too many attempts
\FideloSoftware\Spam\SpamShield::isBanned($store, $request);
```

## Detection rules

- A honeypot renders at most one input per distinct name. Pass `detectZero: true` to count zero as filled.
- TimestampStrategy accepts an optional `ttl` in seconds (default 1200). Missing timestamps pass.
- LinkStrategy without a field list checks no fields, as in 2.2.1. Use `['*']` for all eligible fields
  or select individual names. Names containing `url` are skipped. Pass `caseInsensitive: true` to
  match uppercase HTTP, HTTPS and FTP schemes as well.
- ValueBlacklistStrategy uses loose comparisons by default. Pass `strict: true` for exact string
  comparison and to skip missing fields.
- IP bans use `$request->ip()` by default. The submitted `X-Originating-IP` parameter is untrusted
  by default. For legacy integrations only, list exact direct peer addresses in `trustedOriginProxies`.
  Only allow proxies that always overwrite the submitted field with a verified client address.
  An invalid value falls back to the request IP. For custom resolution implement `Contracts\ClientIpResolver`
  and pass it as `ipResolver`. This takes precedence over the list. Use a trusted server-side identity. Returning null skips IP bans and
  IP-based rate checks. A request built only from form fields may have no IP.

## Scoring and observation

```php
use FideloSoftware\Spam\Configuration;
use FideloSoftware\Spam\SpamShield;
use FideloSoftware\Spam\Strategies\HoneypotStrategy;
use FideloSoftware\Spam\Strategies\LinkStrategy;

$config = new Configuration(
    scoring: true,
    threshold: 100,
    scores: [HoneypotStrategy::class => 40, LinkStrategy::class => 60],
    cachePrefix: 'tenant-42:contact',
    observeOnly: true,
);
$shield = new SpamShield([new HoneypotStrategy(3), new LinkStrategy(1, ['*'])], $store, $logger, $config);

$report = $shield->analyze($form, $request);
$report->isSpam();
$report->getScore();
$report->getResults();
$report->getTriggeredStrategies();

// Call once on actual submission. In observation mode only the decision is logged.
$shield->detect($form, $request);
```

Classic mode stops at the first hit. Scoring evaluates all rules, including those after the threshold
is reached. A hit without an explicit weight contributes the full threshold. A zero weight records a
signal only. An existing ban or an evaluated hit listed in `immediateBans` overrides the score.
A matching immediate rule blocks the current submission and bans the resolved IP on enforcement.
Classic mode never reaches rules after its first hit, so put immediate rules first.

`analyze()` previews the current submission without recording attempts, consuming timestamps,
incrementing rate counters or inserting duplicate keys. It reports an existing ban via `$report->banned`.
Keep the report server-side. It contains strategy objects and may include private application data.
Calling `detect()` re-evaluates the request and applies the decision. For an enforced match the
exception carries the first matching strategy, with an immediate ban taking precedence.

`observeOnly: true` makes `detect()` log the score, verdict and matching class names through the supplied
logger. It skips enforcement and ban writes, processes the usual lifecycle cleanup, and uses separate
rate and duplicate keys. Use a separate prefix for independent experiments. Leave observation off
on a shield that must enforce existing protections.

`maxAttempts` defaults to 5. A ban applies when the stored count exceeds that number. The default
`banDuration` is 86400 seconds, refreshed on blocked requests. Pass the same configuration to
`SpamShield::isBanned($store, $request, $config)` for a matching pre-check. A nonempty `cachePrefix`
separates ban keys, timestamps, rate limits, duplicates and token signatures across tenants.
Keep it stable from form rendering through submission.

### Custom strategies

Existing subclasses of `Strategies\AbstractStrategy` continue to work. A minimal new rule can
implement `Contracts\Strategy` with `detect(Form $form, Request $request): bool` and add
`InitializesForm`, `RendersHtml` or `CleansUp` as needed. Plain detection must be free of external
side effects. Stateful rules should implement `ContextualStrategy` and honor `$context->readOnly`
in `evaluate()`. The context provides the form, request, resolved IP, timestamp and cache prefix.
Use `CacheScoped` for rules that also need the prefix while loading or rendering.
Custom rules that write in `detect()` must adopt this contract before using preview mode.

## Optional strategies in 3.0.0

All seven strategies are opt-in. Import the classes from `FideloSoftware\Spam\Strategies`.
Choose individual checks per form. Values below illustrate a contact form, not booking defaults.

```php
use FideloSoftware\Spam\Strategies;

$scope = $tenantId . ':contact';
$strategies = [
    new Strategies\RateLimitStrategy($store, $scope, 5, 60),
    new Strategies\FormTokenStrategy($formSecret, 1800),
    new Strategies\DisposableEmailStrategy($disposableDomains, ['email']),
    new Strategies\SuspiciousDomainStrategy($blockedDomains, ['message']),
    new Strategies\RepeatedContentStrategy(['subject', 'message', 'notes'], 3, 12),
    new Strategies\ContentPatternStrategy(['~\bpromo\s+code\b~i'], ['message']),
    new Strategies\DuplicateSubmissionStrategy($store, $scope, ['email', 'message'], 300),
];
$spamshield = new \FideloSoftware\Spam\SpamShield($strategies, $store);
```

In classic mode the first match stops detection and counts towards the IP ban if a client IP is available.
Put rate limiting first to count all non-banned submissions. In classic mode put duplicate checking last so an earlier
rejection does not mark the submission as seen. Scoring evaluates duplicate checks even when other rules match. A duplicate means an attempt reached this check, not
that the business operation succeeded. Allow for legitimate retries before enabling it on payment forms.

### Request and cache requirements

- **RateLimitStrategy** allows the first `limit` submissions in each fixed window of `seconds`.
  Use a stable, tenant-specific form scope across visits. If no IP is resolved, this check skips
  the submission. Pass `clientId` as the fifth argument to use an application-resolved identifier instead.
  Never use a client-supplied field as the identifier. A scope is shared by all clients using the same cache.
- **FormTokenStrategy** requires a dedicated, server-side random secret of at least 32 bytes, shared by
  rendering and submission. Keep it out of client-visible state. Render `$spamshield->html($form)`
  inside the form and submit the hidden `_spamshield_token` in the request passed to `detect()`.
  The UID must be stable for this visit and distinct across forms and tenants. Do not share rendered
  tokens via page caches. A token proves issuance, not human interaction. It can be reused during its
  lifetime (default 1800 seconds). Keep normal CSRF protection enabled.
- **DuplicateSubmissionStrategy** compares a digest of the selected, trimmed, case-sensitive strings
  in a stable form scope for the configured seconds. Missing, empty or non-string fields skip the check.
  Select required fields that identify a submission. Exclude timestamps, tokens and optional metadata.
- Use a shared cache with atomic `add` and `increment` for concurrent requests. Stores without `add`
  use a non-atomic read followed by a write for initialization.

### Local content rules

Use top-level field names returned by `Form::getFieldValues()`. Non-string values are skipped.
No external domain checks or automatic list downloads are performed.

- **DisposableEmailStrategy** checks the domain after the last `@` in an address. Default field: `email`.
- **SuspiciousDomainStrategy** checks the hosts of HTTP, HTTPS, FTP and `www.` links in selected text.
  Supply each strategy with a non-empty list of ASCII domain names such as `['blocked.example']`.
  Matching includes subdomains and ignores case. Paths and lookalike suffixes do not count.
- **RepeatedContentStrategy** compares distinct selected fields after normalizing case and whitespace.
  The defaults require three matching fields with at least twelve characters each.
- **ContentPatternStrategy** matches any configured PCRE expression in the selected fields.
  Use only reviewed expressions from trusted configuration. Invalid expressions are rejected at construction.
