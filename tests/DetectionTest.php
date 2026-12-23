<?php

use FideloSoftware\Spam\Configuration;
use FideloSoftware\Spam\Contracts\ClientIpResolver;
use FideloSoftware\Spam\Contracts\Form;
use FideloSoftware\Spam\Contracts\Strategy;
use FideloSoftware\Spam\Exceptions\BannedException;
use FideloSoftware\Spam\Exceptions\SpamDetectionException;
use FideloSoftware\Spam\SpamShield;
use FideloSoftware\Spam\Strategies\AbstractStrategy;
use FideloSoftware\Spam\Strategies\DuplicateSubmissionStrategy;
use FideloSoftware\Spam\Strategies\FormTokenStrategy;
use FideloSoftware\Spam\Strategies\HoneypotStrategy;
use FideloSoftware\Spam\Strategies\LinkStrategy;
use FideloSoftware\Spam\Strategies\RateLimitStrategy;
use FideloSoftware\Spam\Strategies\TimestampStrategy;
use FideloSoftware\Spam\Strategies\ValueBlacklistStrategy;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

beforeEach(function () {
	$this->form = new class implements Form {
		public array $values = ['message' => 'https://example.test https://second.test', 'number' => '01'];

		public function getUid(): string
		{
			return 'visit';
		}

		public function getFieldValues(): array
		{
			return $this->values;
		}
	};
	$this->store = new ArrayStore();
	$this->request = Request::create('/', 'POST', ['fax' => 'bot'], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
	$this->honey = new HoneypotStrategy(1, ['fax']);
	$this->links = new LinkStrategy(1, ['*']);
});

test('Agency defaults and explicit School wildcard keep 2.2.1 semantics', function () {
	$zero = new Request(['fax' => '0']);
	expect((new LinkStrategy(1))->detect($this->form, $this->request))->toBeFalse()
		->and($this->links->detect($this->form, $this->request))->toBeTrue()
		->and($this->honey->detect($this->form, $zero))->toBeFalse()
		->and((new ValueBlacklistStrategy(['number' => '1']))->detect($this->form, $zero))->toBeTrue()
		->and((new ValueBlacklistStrategy(['absent' => '']))->detect($this->form, $zero))->toBeTrue();
	$this->form->values = ['message' => 'HTTPS://example.test'];
	expect((new LinkStrategy(0, ['*']))->detect($this->form, $zero))->toBeFalse();
});

test('Classic detection stops at the original first strategy and cleans up all strategies', function () {
	$last = new class extends AbstractStrategy {
		public int $calls = 0;
		public int $cleanups = 0;

		public function detect(Form $form, Request $request): bool
		{
			$this->calls++;
			return true;
		}

		public function cleanUp(Form $form): void
		{
			$this->cleanups++;
		}
	};
	$shield = new SpamShield([$this->honey, $last], $this->store);
	expect(fn () => $shield->detect($this->form, $this->request))
		->toThrow(function (SpamDetectionException $e) {
			expect($e->getStrategy())->toBe($this->honey);
		});
	expect($last->calls)->toBe(0)->and($last->cleanups)->toBe(1)
		->and($this->store->get('spamshield_attempts_192.0.2.1'))->toBe(1);
});

test('Scores accumulate at the threshold and only enforcement records one attempt', function () {
	$config = new Configuration(scoring: true, scores: [HoneypotStrategy::class => 40, LinkStrategy::class => 60]);
	$shield = new SpamShield([$this->honey, $this->links], $this->store, configuration: $config);
	$report = $shield->analyze($this->form, $this->request);
	expect($report->isSpam())->toBeTrue()->and($report->getScore())->toBe(100)
		->and($report->getResults()[0]->context)->toBe(['attr' => 'fax'])
		->and($report->getTriggeredStrategies())->toBe([$this->honey, $this->links])
		->and($this->store->get('spamshield_attempts_192.0.2.1'))->toBeNull();
	expect(fn () => $shield->detect($this->form, $this->request))->toThrow(SpamDetectionException::class);
	expect($this->store->get('spamshield_attempts_192.0.2.1'))->toBe(1);

	$clean = new SpamShield([$this->honey], $this->store, configuration: $config);
	expect($clean->analyze($this->form, $this->request)->isSpam())->toBeFalse()
		->and($clean->detect($this->form, $this->request))->toBeNull()
		->and($this->store->get('spamshield_attempts_192.0.2.1'))->toBe(1);
});

test('A detect-only implementation supports immediate bans and tenant isolation', function () {
	$rule = new class implements Strategy {
		public function detect(Form $form, Request $request): bool
		{
			return true;
		}
	};
	$config = new Configuration(
		scoring: true,
		banDuration: 30,
		scores: [$rule::class => 0],
		immediateBans: [$rule::class],
		cachePrefix: 'school',
	);
	$shield = new SpamShield([$rule], $this->store, configuration: $config);
	$shield->onload($this->form, $this->request);
	expect($shield->html($this->form))->toBe('');
	try {
		$now = Carbon::now();
		Carbon::setTestNow($now);
		expect(fn () => $shield->detect($this->form, $this->request))->toThrow(SpamDetectionException::class);
		expect(SpamShield::isBanned($this->store, $this->request, $config))->toBeTrue()
			->and(SpamShield::isBanned($this->store, $this->request))->toBeFalse()
			->and(SpamShield::isBanned($this->store, $this->request, new Configuration(cachePrefix: 'agency')))
			->toBeFalse();
		expect(fn () => $shield->detect($this->form, $this->request))->toThrow(BannedException::class);
		Carbon::setTestNow($now->copy()->addSeconds(31));
		expect(SpamShield::isBanned($this->store, $this->request, $config))->toBeFalse();
	} finally {
		Carbon::setTestNow();
	}
});

test('Observation logs only the decision and never blocks or extends a ban', function () {
	$logger = Mockery::spy(LoggerInterface::class);
	$config = new Configuration(observeOnly: true);
	$shield = new SpamShield([$this->honey], $this->store, $logger, $config);
	$this->store->put('spamshield_attempts_192.0.2.1', 6, 60);
	expect($shield->analyze($this->form, $this->request)->banned)->toBeTrue()
		->and(SpamShield::isBanned($this->store, $this->request, $config))->toBeFalse()
		->and($shield->detect($this->form, $this->request))->toBeNull()
		->and($this->store->get('spamshield_attempts_192.0.2.1'))->toBe(6);
	$logger->shouldHaveReceived('info')->once()->with('SpamShield observation', [
		'spam' => true, 'banned' => true, 'score' => 100, 'strategies' => [HoneypotStrategy::class],
	]);
});

test('Analysis does not consume timestamps, counts or duplicate keys', function () {
	$rules = [
		new TimestampStrategy($this->store, 60),
		new RateLimitStrategy($this->store, 'form', 1, 3600),
		new DuplicateSubmissionStrategy($this->store, 'form', ['message']),
	];
	$a = new SpamShield($rules, $this->store, configuration: new Configuration(scoring: true, cachePrefix: 'A'));
	$b = new SpamShield($rules, $this->store, configuration: new Configuration(scoring: true, cachePrefix: 'B'));
	$a->onload($this->form, $this->request);
	foreach ([1, 2] as $i) {
		expect($a->analyze($this->form, $this->request)->getScore())->toBe(100);
	}
	expect($b->analyze($this->form, $this->request)->isSpam())->toBeFalse();
	expect(fn () => $a->detect($this->form, $this->request))->toThrow(SpamDetectionException::class);
	expect($a->analyze($this->form, $this->request)->getTriggeredStrategies())->toBe([$rules[1], $rules[2]])
		->and($b->analyze($this->form, $this->request)->isSpam())->toBeFalse();
});

test('Form tokens cannot cross tenants even for identical form IDs', function () {
	$rule = new FormTokenStrategy(random_bytes(32));
	$a = new SpamShield([$rule], $this->store, configuration: new Configuration(cachePrefix: 'A'));
	$b = new SpamShield([$rule], $this->store, configuration: new Configuration(cachePrefix: 'B'));
	preg_match('/name="_spamshield_token" value="([^"]+)"/', $a->html($this->form), $matches);
	$request = new Request(['_spamshield_token' => $matches[1]]);
	expect($a->analyze($this->form, $request)->isSpam())->toBeFalse()
		->and($b->analyze($this->form, $request)->isSpam())->toBeTrue();
});

test('An application resolver supplies the trusted address for bans and rate limiting', function () {
	$resolver = new class implements ClientIpResolver {
		public function resolve(Request $request): ?string
		{
			return '192.0.2.9';
		}
	};
	$config = new Configuration(maxAttempts: 0, ipResolver: $resolver);
	$shield = new SpamShield([new RateLimitStrategy($this->store, 'x', 1, 3600)], $this->store, configuration: $config);
	$request = new Request();
	$shield->detect($this->form, $request);
	expect(fn () => $shield->detect($this->form, $request))->toThrow(SpamDetectionException::class);
	expect(SpamShield::isBanned($this->store, $request, $config))->toBeTrue();
});

test('Invalid scoring settings fail at construction', function () {
	expect(fn () => new Configuration(threshold: 0))->toThrow(InvalidArgumentException::class)
		->and(fn () => new Configuration(scores: [LinkStrategy::class => -1]))->toThrow(InvalidArgumentException::class)
		->and(fn () => new Configuration(immediateBans: ['unknown']))->toThrow(InvalidArgumentException::class);
});

test('Observation records rate signals separately from live traffic', function () {
	$rule = new RateLimitStrategy($this->store, 'f', 1, 3600);
	$shadow = new SpamShield([$rule], $this->store, configuration: new Configuration(observeOnly: true));
	$live = new SpamShield([$rule], $this->store);
	$shadow->detect($this->form, $this->request);
	expect($shadow->analyze($this->form, $this->request)->isSpam())->toBeTrue()
		->and($live->analyze($this->form, $this->request)->isSpam())->toBeFalse();
});

test('Classic IP ban threshold and key stay compatible with stored counts', function () {
	$key = 'spamshield_attempts_192.0.2.1';
	$this->store->put($key, 5, 60);
	expect(SpamShield::isBanned($this->store, $this->request))->toBeFalse();
	$shield = new SpamShield([$this->honey], $this->store);
	expect(fn () => $shield->detect($this->form, $this->request))->toThrow(SpamDetectionException::class);
	expect(SpamShield::isBanned($this->store, $this->request))->toBeTrue();
	expect(fn () => $shield->detect($this->form, $this->request))->toThrow(BannedException::class);
	expect($this->store->get($key))->toBe(7);
});

test('Only configured forwarding servers can supply a validated origin IP', function () {
	$request = Request::create('/', 'POST', ['X-Originating-IP' => '192.0.2.8'], [], [], [
		'REMOTE_ADDR' => '192.0.2.1',
	]);
	$this->store->put('spamshield_attempts_192.0.2.8', 6, 60);
	$trusted = new Configuration(trustedOriginProxies: ['192.0.2.1']);
	$other = new Configuration(trustedOriginProxies: ['192.0.2.5']);
	expect(SpamShield::isBanned($this->store, $request, $trusted))->toBeTrue()
		->and(SpamShield::isBanned($this->store, $request, $other))->toBeFalse();
	$request->merge(['X-Originating-IP' => ['invalid']]);
	expect(SpamShield::isBanned($this->store, $request, $trusted))->toBeFalse();
});
