<?php

namespace FideloSoftware\Spam;

use FideloSoftware\Spam\Contracts\CacheScoped;
use FideloSoftware\Spam\Contracts\CleansUp;
use FideloSoftware\Spam\Contracts\ContextualStrategy;
use FideloSoftware\Spam\Contracts\Form;
use FideloSoftware\Spam\Contracts\InitializesForm;
use FideloSoftware\Spam\Contracts\RendersHtml;
use FideloSoftware\Spam\Contracts\Strategy;
use FideloSoftware\Spam\Detection\DetectionContext;
use FideloSoftware\Spam\Detection\DetectionReport;
use FideloSoftware\Spam\Detection\DetectionResult;
use FideloSoftware\Spam\Exceptions\BannedException;
use FideloSoftware\Spam\Exceptions\SpamDetectionException;
use FideloSoftware\Spam\Strategies\AbstractStrategy;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

class SpamShield
{
	public const MAX_ATTEMPTS = 5;

	// Old serialized instances do not have a configuration.
	private ?Configuration $configuration = null;

	/** @param Strategy[]|Collection<int, Strategy> $strategies */
	public function __construct(
		private array|Collection $strategies,
		private Store $store,
		private ?LoggerInterface $logger = null,
		?Configuration $configuration = null,
	) {
		$this->configuration = $configuration ?? new Configuration();
		$this->strategies = new Collection($strategies);
		$prefix = $this->configuration->namespacePrefix();
		if ($prefix !== '') {
			$this->strategies = $this->strategies->map(static function (Strategy $strategy) use ($prefix) {
				if ($strategy instanceof CacheScoped) {
					return $strategy->withCachePrefix($prefix);
				}
				return $strategy;
			});
		}
	}

	private function config(): Configuration
	{
		return $this->configuration ??= new Configuration();
	}

	public static function isBanned(Store $store, Request $request, ?Configuration $configuration = null): bool
	{
		$config = $configuration ?? new Configuration();
		$bans = new BanManager($store, $config);
		return !$config->observeOnly && $bans->isBanned($bans->resolve($request));
	}

	public function onload(Form $form, Request $request): void
	{
		foreach ($this->strategies as $strategy) {
			if ($strategy instanceof InitializesForm) {
				$strategy->onload($form, $request);
			}
		}
	}

	public function html(Form $form): string
	{
		$parts = [];
		foreach ($this->strategies as $strategy) {
			if ($strategy instanceof RendersHtml) {
				$parts[] = $strategy->html($form);
			}
		}
		$html = implode("\r\n", $parts);

		if (strlen($html) > 0) {

			// Generate a random css class for styling
			$class = '__hp-'.Str::random(5);

			// Hide all html parts via CSS by avoiding display: none;
			$finalHtml = '
				<style>
					.%s {
						opacity: 0;
						position: absolute;
						top: 0;
						left: 0;
						height: 0;
						width: 0;
						z-index: -1;
					}
				</style>
				<div class="%s">%s</div>
			';

			return sprintf($finalHtml, $class, $class, $html);
		}

		return '';
	}

	public function analyze(Form $form, Request $request): DetectionReport
	{
		$bans = new BanManager($this->store, $this->config());
		$ip = $bans->resolve($request);
		return $this->evaluate($form, $request, $ip, $bans->isBanned($ip), true);
	}

	/** @throws BannedException|SpamDetectionException */
	public function detect(Form $form, Request $request)
	{
		$bans = new BanManager($this->store, $this->config());
		$ip = $bans->resolve($request);
		$banned = $bans->isBanned($ip);
		if ($banned && !$this->config()->observeOnly) {
			$bans->record($ip);
			$this->logger?->info('Banned', []);
			throw new BannedException('Banned!');
		}

		$report = $this->evaluate($form, $request, $ip, $banned, false);
		foreach ($this->strategies as $strategy) {
			if ($strategy instanceof CleansUp) {
				$strategy->cleanUp($form);
			}
		}

		$matches = $report->getTriggeredStrategies();
		if ($this->config()->observeOnly) {
			$this->logger?->info('SpamShield observation', [
				'spam' => $report->isSpam(),
				'banned' => $banned,
				'score' => $report->getScore(),
				'strategies' => array_map('get_class', $matches),
			]);
			return;
		}

		if ($report->isSpam()) {
			$immediate = $report->immediateBan();
			$trigger = $immediate ?? $matches[0];
			$bans->record($ip, $immediate !== null);
			$this->logger?->info('Spam detected by strategy', [
				'strategy' => $trigger::class,
				'info' => $trigger instanceof AbstractStrategy ? $trigger->getInfo() : [],
			]);
			throw (new SpamDetectionException('Spam detected!'))->strategy($trigger);
		}
	}

	private function evaluate(
		Form $form,
		Request $request,
		?string $ip,
		bool $banned,
		bool $readOnly,
	): DetectionReport {
		$config = $this->config();
		$prefix = $config->namespacePrefix();
		if ($config->observeOnly) {
			$prefix .= 'observe:';
		}
		$context = new DetectionContext($form, $request, $ip, $readOnly, $prefix);
		$results = [];
		$score = 0;
		$spam = $banned;
		foreach ($this->strategies as $strategy) {
			$hit = $strategy instanceof ContextualStrategy
				? $strategy->evaluate($context)
				: $strategy->detect($form, $request);
			$points = $hit ? ($config->scores[$strategy::class] ?? $config->threshold) : 0;
			$immediate = $hit && in_array($strategy::class, $config->immediateBans, true);
			$score += $points;
			$results[] = new DetectionResult(
				$strategy,
				$hit,
				$points,
				$hit ? $strategy::class : '',
				$readOnly && $hit && $strategy instanceof AbstractStrategy ? $strategy->getInfo() : [],
				$immediate,
			);
			if ($hit && (!$config->scoring || $immediate || $score >= $config->threshold)) {
				$spam = true;
				if (!$config->scoring) {
					break;
				}
			}
		}

		return new DetectionReport($results, $score, $spam, $banned);
	}

	public function getLogger(): ?LoggerInterface
	{
		return $this->logger;
	}
}
