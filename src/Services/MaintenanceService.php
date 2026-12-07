<?php

namespace Daycry\Maintenance\Services;

use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use Daycry\Maintenance\Config\Maintenance as MaintenanceConfig;
use Daycry\Maintenance\DTO\MaintenanceData;
use Daycry\Maintenance\Libraries\IpChecker;
use Daycry\Maintenance\Libraries\TrustedProxies;
use Daycry\Maintenance\Storage\StorageFactory;
use Daycry\Maintenance\Storage\StorageInterface;
use Config\Services;
use Throwable;

/**
 * Single source of truth for maintenance-mode logic.
 *
 * All bypass evaluation, timing-safe comparisons and event dispatching lives
 * here so Controllers, Filters and CLI commands can share one code path.
 */
class MaintenanceService
{
    private readonly StorageInterface $storage;
    private readonly IpChecker $ipChecker;
    private ?CacheInterface $cache;

    public function __construct(
        private readonly MaintenanceConfig $config,
        ?StorageInterface $storage = null,
        ?IpChecker $ipChecker = null,
        ?CacheInterface $cache = null,
    ) {
        $this->storage   = $storage ?? StorageFactory::make($config);
        $this->ipChecker = $ipChecker ?? new IpChecker();
        $this->cache     = $cache;
    }

    public function isActive(): bool
    {
        return $this->storage->isActive();
    }

    public function getData(): ?MaintenanceData
    {
        return $this->storage->getData();
    }

    /**
     * Evaluate whether the given request should be allowed through. Pure: it
     * neither throws nor sets headers. The caller (Filter/Controller) decides
     * how to react to a {@see CheckResult::denied()} outcome.
     */
    public function check(IncomingRequest $request): CheckResult
    {
        if (! $this->isActive()) {
            return CheckResult::inactive();
        }

        $data = $this->getData();
        if ($data === null) {
            // Corrupt data — fail open to avoid locking the site out.
            $this->log('error', 'Maintenance mode data is invalid or corrupted');

            return CheckResult::inactive();
        }

        $now = time();

        // Scheduled window: not started yet → let traffic through.
        if ($data->isPending($now)) {
            return CheckResult::pending();
        }

        // Scheduled window: ended → auto-deactivate and let traffic through.
        if ($data->isExpired($now)) {
            $this->storage->remove();
            $this->log('info', 'Scheduled maintenance window expired; auto-deactivated');
            Events::trigger('maintenance.scheduled.expired', ['data' => $data]);

            return CheckResult::inactive();
        }

        // Bypass routes (healthchecks, webhooks) — checked before any auth.
        if ($this->matchesBypassRoute($request)) {
            return CheckResult::bypassedRoute();
        }

        // The --redirect target itself must stay reachable, otherwise a
        // same-site redirect (e.g. --redirect=/status) loops forever.
        if ($this->isRedirectTarget($request, $data)) {
            return CheckResult::redirectTarget();
        }

        $clientIp = $this->resolveClientIp($request);

        $providedSecret = $request->getGet('maintenance_secret');
        $providedSecret = is_string($providedSecret) ? $providedSecret : '';
        $secretAllowed  = true;

        if ($providedSecret !== '' && $this->isSecretThrottled($clientIp)) {
            // Too many wrong guesses from this IP: ignore secrets entirely
            // (even a correct one) until the window expires.
            $secretAllowed = false;
            $this->log('warning', 'Maintenance secret attempts throttled for IP: ' . $clientIp);
            Events::trigger('maintenance.secret_throttled', ['ip' => $clientIp]);
        }

        // 1. Config-level secret bypass (?maintenance_secret=...)
        if ($secretAllowed && $this->config->allowSecretBypass && $this->config->secretBypassKey !== '') {
            $provided = $providedSecret;
            if ($provided !== '' && hash_equals($this->config->secretBypassKey, $provided)) {
                $this->log('info', 'Maintenance bypassed via config secret from IP: ' . $clientIp);
                $this->dispatchBypass('config_secret', $clientIp);

                return CheckResult::bypassed('config_secret', $this->buildAutoCookie($data));
            }
        }

        // 2. Window-level secret stored in the maintenance data
        if ($secretAllowed && $data->secret_bypass && $data->secret_key !== '') {
            $provided = $providedSecret;
            if ($provided !== '' && hash_equals($data->secret_key, $provided)) {
                $this->log('info', 'Maintenance bypassed via data secret from IP: ' . $clientIp);
                $this->dispatchBypass('data_secret', $clientIp);

                return CheckResult::bypassed('data_secret', $this->buildAutoCookie($data));
            }
        }

        // A secret was supplied but matched nothing: count it as a failed guess.
        if ($secretAllowed && $providedSecret !== '') {
            $this->recordFailedSecret($clientIp);
        }

        // 3. Allow-listed IP / CIDR
        if ($data->allowed_ips !== [] && $this->ipChecker->checkIp($clientIp, $data->allowed_ips)) {
            $this->log('info', 'Maintenance bypassed for allowed IP: ' . $clientIp);
            $this->dispatchBypass('ip', $clientIp);

            return CheckResult::bypassed('ip');
        }

        // 4. Pre-issued bypass cookie
        if ($data->cookie_name !== '' && $data->cookie_value !== '') {
            $provided = (string) ($request->getCookie($data->cookie_name) ?? '');
            if ($provided !== '' && hash_equals($data->cookie_value, $provided)) {
                $this->log('info', 'Maintenance bypassed via cookie for IP: ' . $clientIp);
                $this->dispatchBypass('cookie', $clientIp);

                return CheckResult::bypassed('cookie');
            }
        }

        // No bypass matched — denied.
        $this->log('info', 'Maintenance blocking access from IP: ' . $clientIp);
        Events::trigger('maintenance.access_denied', [
            'ip'   => $clientIp,
            'data' => $data,
        ]);

        return CheckResult::denied();
    }

    /**
     * Retry-After value in seconds. With $retryAfterFromEstimatedEnd enabled
     * and a future estimated end on the window, returns the time remaining
     * until that end; otherwise the fixed $retryAfterSeconds.
     */
    public function getRetryAfterSeconds(?MaintenanceData $data = null): int
    {
        if ($this->config->retryAfterFromEstimatedEnd) {
            $data ??= $this->getData();
            if ($data !== null && $data->estimated_end !== null) {
                $remaining = $data->estimated_end - time();
                if ($remaining > 0) {
                    return $remaining;
                }
            }
        }

        return $this->config->retryAfterSeconds;
    }

    /**
     * The message to show visitors: the window's message, else the configured
     * default. A value of the form `lang:File.key` is translated with lang()
     * at render time, so one stored window can be shown in each visitor's
     * locale.
     */
    public function resolveMessage(?MaintenanceData $data = null): string
    {
        $message = $data === null ? '' : $data->message;
        if ($message === '') {
            $message = $this->config->defaultMessage;
        }

        if (str_starts_with($message, 'lang:')) {
            $key = trim(substr($message, 5));
            if ($key !== '') {
                $translated = lang($key);

                return is_string($translated) ? $translated : $key;
            }
        }

        return $message;
    }

    public function getDefaultMessage(): string
    {
        return $this->config->defaultMessage;
    }

    public function getConfig(): MaintenanceConfig
    {
        return $this->config;
    }

    /**
     * Pick the right view template for the active environment + window.
     * Priority: window override → templateByEnv → customTemplate → bundled.
     */
    public function resolveTemplate(?MaintenanceData $data = null): string
    {
        $data ??= $this->getData();

        if ($data !== null && $data->render_template !== '') {
            return $data->render_template;
        }

        $envKey = defined('ENVIRONMENT') ? ENVIRONMENT : 'production';
        if (isset($this->config->templateByEnv[$envKey])
            && $this->config->templateByEnv[$envKey] !== '') {
            return $this->config->templateByEnv[$envKey];
        }

        return $this->config->customTemplate;
    }

    /**
     * Decide whether to respond with JSON for this request. True when the
     * request asks for JSON (Accept) or when the URI matches one of the
     * configured $jsonRoutes patterns.
     */
    public function shouldRespondJson(IncomingRequest $request): bool
    {
        $accept = $request->getHeaderLine('Accept');
        if ($accept !== '' && str_contains(strtolower($accept), strtolower('application/json'))) {
            return true;
        }

        $path = $this->safePath($request);
        if ($path === '') {
            return false;
        }

        foreach ($this->config->jsonRoutes as $pattern) {
            if ($this->pathMatches($path, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match the current request URI against $config->bypassRoutes patterns.
     * Trailing `*` wildcards are supported.
     */
    private function matchesBypassRoute(IncomingRequest $request): bool
    {
        if ($this->config->bypassRoutes === []) {
            return false;
        }

        $path = $this->safePath($request);
        if ($path === '') {
            return false;
        }

        foreach ($this->config->bypassRoutes as $pattern) {
            if ($this->pathMatches($path, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the request points at the window's redirect target on this
     * same host. Off-site targets (other host) can never loop, so they are
     * ignored.
     */
    private function isRedirectTarget(IncomingRequest $request, MaintenanceData $data): bool
    {
        if ($data->redirect_url === '') {
            return false;
        }

        $target = parse_url($data->redirect_url);
        if ($target === false) {
            return false;
        }

        if (isset($target['host'])) {
            try {
                $requestHost = strtolower($request->getUri()->getHost());
            } catch (Throwable) {
                return false;
            }

            if ($requestHost === '' || strtolower($target['host']) !== $requestHost) {
                return false;
            }
        }

        $path = $this->safePath($request);
        if ($path === '') {
            return false;
        }

        $targetPath = '/' . ltrim($target['path'] ?? '', '/');

        return rtrim($path, '/') === rtrim($targetPath, '/');
    }

    /**
     * Read the request path defensively. Returns '' when no URI is available
     * (e.g. mocked test requests that don't stub getUri()).
     */
    private function safePath(IncomingRequest $request): string
    {
        try {
            $uri = $request->getUri();
        } catch (Throwable) {
            return '';
        }

        if ($uri === null) {
            return '';
        }

        return '/' . ltrim((string) $uri->getPath(), '/');
    }

    private function pathMatches(string $path, string $pattern): bool
    {
        $pattern = '/' . ltrim($pattern, '/');

        if (str_ends_with($pattern, '*')) {
            $prefix = substr($pattern, 0, -1);

            return str_starts_with($path, $prefix);
        }

        return $path === $pattern;
    }

    /**
     * Build the auto-issued bypass cookie payload, or null if disabled.
     *
     * @return array{name: string, value: string, lifetime: int}|null
     */
    private function buildAutoCookie(MaintenanceData $data): ?array
    {
        if (! $this->config->autoIssueBypassCookie) {
            return null;
        }

        if ($data->cookie_name === '' || $data->cookie_value === '') {
            return null;
        }

        return [
            'name'     => $data->cookie_name,
            'value'    => $data->cookie_value,
            'lifetime' => $this->config->bypassCookieLifetime,
        ];
    }

    private function resolveClientIp(IncomingRequest $request): string
    {
        $ip = $request->getIPAddress();
        $ip = $ip !== '' ? $ip : '0.0.0.0';

        if ($this->config->trustedProxyPresets === []) {
            return $ip;
        }

        // Only trust the CDN header when the TCP peer really is the CDN.
        $remote = $request->getServer('REMOTE_ADDR');
        $remote = is_string($remote) && $remote !== '' ? $remote : $ip;

        foreach ($this->config->trustedProxyPresets as $name) {
            $preset = TrustedProxies::get((string) $name);
            if ($preset === null || ! $this->ipChecker->checkIp($remote, $preset['ranges'])) {
                continue;
            }

            $forwarded = trim($request->getHeaderLine($preset['header']));
            if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }

        return $ip;
    }

    private function isSecretThrottled(string $ip): bool
    {
        if ($this->config->secretMaxAttempts <= 0) {
            return false;
        }

        $state = $this->attemptState($ip);

        return $state !== null && $state['count'] >= $this->config->secretMaxAttempts;
    }

    private function recordFailedSecret(string $ip): void
    {
        if ($this->config->secretMaxAttempts <= 0) {
            return;
        }

        $now   = time();
        $state = $this->attemptState($ip) ?? ['count' => 0, 'reset' => $now + max(1, $this->config->secretAttemptWindow)];
        $state['count']++;

        try {
            $this->cache()->save($this->attemptKey($ip), $state, max(1, $state['reset'] - $now));
        } catch (Throwable $e) {
            $this->log('error', 'Failed to record maintenance secret attempt: ' . $e->getMessage());
        }
    }

    /**
     * @return array{count: int, reset: int}|null
     */
    private function attemptState(string $ip): ?array
    {
        try {
            $state = $this->cache()->get($this->attemptKey($ip));
        } catch (Throwable) {
            return null;
        }

        if (! is_array($state) || ! isset($state['count'], $state['reset']) || (int) $state['reset'] <= time()) {
            return null;
        }

        return ['count' => (int) $state['count'], 'reset' => (int) $state['reset']];
    }

    private function attemptKey(string $ip): string
    {
        // Cache keys may not contain ':' etc., so hash the IP.
        return 'maintenance_secret_attempts_' . hash('sha256', $ip);
    }

    private function cache(): CacheInterface
    {
        return $this->cache ??= Services::cache();
    }

    private function dispatchBypass(string $method, string $ip): void
    {
        Events::trigger('maintenance.bypassed', [
            'method' => $method,
            'ip'     => $ip,
        ]);
    }

    private function log(string $level, string $message): void
    {
        if ($this->config->enableLogging) {
            log_message($level, $message);
        }
    }

    /**
     * Convenience helper: build a service for the currently active config.
     */
    public static function fromCurrentConfig(): self
    {
        /** @var MaintenanceConfig $config */
        $config = config('Maintenance');

        return new self($config);
    }
}
