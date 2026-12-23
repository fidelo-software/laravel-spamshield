<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\CacheScoped;
use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

final class FormTokenStrategy extends AbstractStrategy implements CacheScoped
{
	private string $cachePrefix = '';

	public function withCachePrefix(string $prefix): static
	{
		$copy = clone $this;
		$copy->cachePrefix = $prefix;
		return $copy;
	}

	private const FIELD = '_spamshield_token';

	public function __construct(private string $secret, private int $ttl = 1800)
	{
		if (strlen($secret) < 32 || $ttl < 1) {
			throw new \InvalidArgumentException('Use a secret of at least 32 bytes and a positive lifetime.');
		}
	}

	public function html(Form $form): string
	{
		$issued = time();
		return sprintf(
			'<input type="hidden" name="%s" value="%d.%s">',
			self::FIELD,
			$issued,
			$this->signature($form, $issued)
		);
	}

	public function detect(Form $form, Request $request): bool
	{
		$token = $request->input(self::FIELD);
		if (!is_string($token) || !preg_match('/\A([0-9]{1,10})\.([a-f0-9]{64})\z/', $token, $parts)) {
			return true;
		}

		$issued = (int) $parts[1];
		$age = time() - $issued;
		return $age < 0 || $age >= $this->ttl || !hash_equals($this->signature($form, $issued), $parts[2]);
	}

	private function signature(Form $form, int $issued): string
	{
		return hash_hmac('sha256', $this->cachePrefix . 'spamshield:v1:' . $issued . ':' . $form->getUid(), $this->secret);
	}
}
