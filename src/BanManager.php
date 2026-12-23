<?php

namespace FideloSoftware\Spam;

use Illuminate\Contracts\Cache\Store;
use Illuminate\Http\Request;

final readonly class BanManager
{
	public function __construct(private Store $store, private Configuration $configuration)
	{
	}

	public function resolve(Request $request): ?string
	{
		$resolver = $this->configuration->ipResolver;
		if ($resolver !== null) {
			return $resolver->resolve($request);
		}

		// Only trust a legacy forwarding field if the direct peer is explicitly allowed to set it.
		$proxies = $this->configuration->trustedOriginProxies;
		if (
			$request->exists('X-Originating-IP') &&
			$proxies !== [] &&
			in_array($request->server('REMOTE_ADDR'), $proxies, true)
		) {
			$origin = $request->input('X-Originating-IP');
			if (is_string($origin) && filter_var($origin, FILTER_VALIDATE_IP)) {
				return $origin;
			}
		}

		return $request->ip();
	}

	public function isBanned(?string $ip): bool
	{
		return !empty($ip) && (int) $this->store->get($this->key($ip)) > $this->configuration->maxAttempts;
	}

	public function record(?string $ip, bool $immediate = false): void
	{
		if (empty($ip)) {
			return;
		}

		$key = $this->key($ip);
		$attempts = $immediate ? $this->configuration->maxAttempts + 1 : (int) $this->store->get($key) + 1;
		$this->store->put($key, $attempts, $this->configuration->banDuration);
	}

	private function key(string $ip): string
	{
		return $this->configuration->namespacePrefix() . 'spamshield_attempts_' . $ip;
	}
}
