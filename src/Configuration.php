<?php

namespace FideloSoftware\Spam;

use FideloSoftware\Spam\Contracts\ClientIpResolver;
use FideloSoftware\Spam\Contracts\Strategy;

final readonly class Configuration
{
	/**
	 * @param array<class-string<Strategy>, int> $scores
	 * @param list<class-string<Strategy>> $immediateBans
	 * @param list<string> $trustedOriginProxies Direct peers that overwrite X-Originating-IP.
	 */
	public function __construct(
		public bool $scoring = false,
		public int $threshold = 100,
		public int $maxAttempts = SpamShield::MAX_ATTEMPTS,
		public int $banDuration = 86400,
		public array $scores = [],
		public array $immediateBans = [],
		public bool $observeOnly = false,
		public string $cachePrefix = '',
		public ?ClientIpResolver $ipResolver = null,
		public array $trustedOriginProxies = [],
	) {
		if ($threshold < 1 || $maxAttempts < 0 || $banDuration < 1) {
			throw new \InvalidArgumentException('Invalid threshold, maximum attempts or ban duration.');
		}
		foreach ($trustedOriginProxies as $address) {
			if (!filter_var($address, FILTER_VALIDATE_IP)) {
				throw new \InvalidArgumentException('Expected an IP address for each trusted proxy.');
			}
		}
		$this->validateRules($scores, $immediateBans);
	}

	private function validateRules(array $scores, array $immediateBans): void
	{
		foreach ($scores as $score) {
			if (!is_int($score) || $score < 0) {
				throw new \InvalidArgumentException('Scores must be non-negative integers.');
			}
		}
		foreach (array_merge(array_keys($scores), $immediateBans) as $class) {
			if (!is_string($class) || !is_a($class, Strategy::class, true)) {
				throw new \InvalidArgumentException('Expected a strategy class.');
			}
		}
	}

	public function namespacePrefix(): string
	{
		return $this->cachePrefix === '' ? '' : hash('sha256', $this->cachePrefix) . ':';
	}
}
