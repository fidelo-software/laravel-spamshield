<?php

namespace FideloSoftware\Spam\Detection;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

final readonly class DetectionContext
{
	public function __construct(
		public Form $form,
		public Request $request,
		public ?string $clientIp,
		public bool $readOnly,
		public string $cachePrefix = '',
		public \DateTimeImmutable $timestamp = new \DateTimeImmutable(),
	) {
	}
}
