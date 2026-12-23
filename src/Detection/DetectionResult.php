<?php

namespace FideloSoftware\Spam\Detection;

use FideloSoftware\Spam\Contracts\Strategy;

final readonly class DetectionResult
{
	public function __construct(
		public Strategy $strategy,
		public bool $detected,
		public int $score,
		public string $reason,
		public array $context = [],
		public bool $immediateBan = false,
	) {
	}
}
