<?php

namespace FideloSoftware\Spam\Detection;

use FideloSoftware\Spam\Contracts\Strategy;

final readonly class DetectionReport
{
	/** @param list<DetectionResult> $results */
	public function __construct(
		private array $results,
		private int $score,
		private bool $spam,
		public bool $banned = false,
	) {
	}

	public function isSpam(): bool
	{
		return $this->spam;
	}

	public function getScore(): int
	{
		return $this->score;
	}

	/** @return list<DetectionResult> */
	public function getResults(): array
	{
		return $this->results;
	}

	/** @return list<Strategy> */
	public function getTriggeredStrategies(): array
	{
		$matches = [];
		foreach ($this->results as $result) {
			if ($result->detected) {
				$matches[] = $result->strategy;
			}
		}
		return $matches;
	}

	public function immediateBan(): ?Strategy
	{
		foreach ($this->results as $result) {
			if ($result->immediateBan) {
				return $result->strategy;
			}
		}
		return null;
	}
}
