<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;
use FideloSoftware\Spam\Contracts\ContextualStrategy;
use FideloSoftware\Spam\Detection\DetectionContext;
use Illuminate\Contracts\Cache\Store;

final class RateLimitStrategy extends AbstractStrategy implements ContextualStrategy
{
	public function __construct(
		private Store $store,
		private string $scope,
		private int $limit = 5,
		private int $seconds = 60,
		private ?string $clientId = null
	) {
		if (trim($scope) === '' || $limit < 1 || $seconds < 1) {
			throw new \InvalidArgumentException('Provide a scope, positive limit and window.');
		}
	}

	public function detect(Form $form, Request $request): bool
	{
		return $this->evaluate(new DetectionContext($form, $request, $request->ip(), false));
	}

	public function evaluate(DetectionContext $context): bool
	{
		$client = $this->clientId ?? $context->clientIp;
		if ($client === null || trim($client) === '') {
			return false;
		}

		$window = intdiv($context->timestamp->getTimestamp(), $this->seconds);
		$key = $context->cachePrefix . 'spamshield:rate:' . hash('sha256', serialize([$this->scope, $client, $this->seconds, $window]));
		if ($context->readOnly) {
			return (int) $this->store->get($key) >= $this->limit;
		}
		if (method_exists($this->store, 'add')) {
			if ($this->store->add($key, 1, $this->seconds)) {
				return false;
			}
		} elseif ($this->store->get($key) === null) {
			$this->store->put($key, 1, $this->seconds);
			return false;
		}

		return $this->store->increment($key) > $this->limit;
	}
}
