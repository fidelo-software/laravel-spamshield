<?php

namespace FideloSoftware\Spam\Contracts;

interface CacheScoped extends Strategy
{
	/** Return a separate instance so multiple shields can share a strategy definition. */
	public function withCachePrefix(string $prefix): static;
}
