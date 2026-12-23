<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\CacheScoped;
use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Http\Request;

class TimestampStrategy extends AbstractStrategy implements CacheScoped
{
	private string $cachePrefix = '';
	private int $ttl = 1200;

	public function __construct(private Store $store, private int $minSeconds, int $ttl = 1200)
	{
		if ($ttl < 1) {
			throw new \InvalidArgumentException('The timestamp lifetime must be positive.');
		}
		$this->ttl = $ttl;
	}

	public function withCachePrefix(string $prefix): static
	{
		$copy = clone $this;
		$copy->cachePrefix = $prefix;
		return $copy;
	}

	public function onload(Form $form, Request $request): void
	{
		$this->store->put($this->buildStoreKey($form), time(), $this->ttl);
	}

	public function cleanUp(Form $form): void
	{
		$this->store->forget($this->buildStoreKey($form));
	}

	public function detect(Form $form, Request $request): bool
	{
		$this->log = [];
		$startedAt = $this->store->get($this->buildStoreKey($form));
		if ($startedAt === null) {
			return false;
		}
		$diff = time() - $startedAt;
		if ($diff >= $this->minSeconds) {
			return false;
		}

		$this->info(['seconds' => $diff]);
		return true;
	}

	private function buildStoreKey(Form $form): string
	{
		return $this->cachePrefix . 'spamshield_form_timestamp_' . $form->getUid();
	}
}
