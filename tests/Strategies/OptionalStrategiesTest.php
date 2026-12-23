<?php

use FideloSoftware\Spam\Contracts\Form;
use FideloSoftware\Spam\Exceptions\SpamDetectionException;
use FideloSoftware\Spam\SpamShield;
use FideloSoftware\Spam\Strategies\ContentPatternStrategy;
use FideloSoftware\Spam\Strategies\DisposableEmailStrategy;
use FideloSoftware\Spam\Strategies\DuplicateSubmissionStrategy;
use FideloSoftware\Spam\Strategies\FormTokenStrategy;
use FideloSoftware\Spam\Strategies\RateLimitStrategy;
use FideloSoftware\Spam\Strategies\RepeatedContentStrategy;
use FideloSoftware\Spam\Strategies\SuspiciousDomainStrategy;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->form = new class implements Form {
        public string $uid = 'tenant-a:form-1:visit-1';
        public array $values = [];

        public function getUid(): string
        {
            return $this->uid;
        }

        public function getFieldValues(): array
        {
            return $this->values;
        }
    };
    $this->store = new ArrayStore();
    $this->request = new Request();
});

test('A token works across requests for one form instance only', function () {
    $key = random_bytes(32);
    $shield = new SpamShield([new FormTokenStrategy($key)], $this->store);
    $shield->onload($this->form, $this->request);
    preg_match('/name="_spamshield_token" value="([^"]+)"/', $shield->html($this->form), $matches);
    $request = new Request(['_spamshield_token' => $matches[1]]);
    $strategy = new FormTokenStrategy($key);

    expect($strategy->detect($this->form, $request))->toBeFalse()
        ->and((new FormTokenStrategy(random_bytes(32)))->detect($this->form, $request))->toBeTrue();
    $this->form->uid = 'another-visit';
    expect($strategy->detect($this->form, $request))->toBeTrue();
});

test('Missing or malformed tokens trigger the configured strategy', function ($token) {
    $shield = new SpamShield([new FormTokenStrategy(random_bytes(32))], $this->store);
    $request = new Request(['_spamshield_token' => $token]);
    expect(fn () => $shield->detect($this->form, $request))->toThrow(SpamDetectionException::class);
})->with([null, 'invalid', [['invalid']]]);

test('Expired and future tokens are rejected even with a valid signature', function (int $offset) {
    $key = random_bytes(32);
    $issued = time() + $offset;
    $signature = hash_hmac('sha256', 'spamshield:v1:' . $issued . ':' . $this->form->uid, $key);
    $request = new Request(['_spamshield_token' => $issued . '.' . $signature]);
    expect((new FormTokenStrategy($key, 60))->detect($this->form, $request))->toBeTrue();
})->with([-61, 60]);

test('Duplicate checks ignore changing metadata and expire without extending the window', function () {
    $rule = new DuplicateSubmissionStrategy($this->store, 'a:contact', ['email', 'message'], 60);
    $this->form->values = ['email' => 'name@example.org'];
    expect($rule->detect($this->form, $this->request))->toBeFalse();
    $this->form->values['message'] = ' Hello ';
    try {
        $now = Carbon::now();
        Carbon::setTestNow($now);
        expect($rule->detect($this->form, $this->request))->toBeFalse();
        $this->form->values['message'] = 'Hello';
        $this->form->values['nonce'] = 'different';
        $this->form->uid = 'visit-2';
        Carbon::setTestNow($now->copy()->addSeconds(30));
        expect($rule->detect($this->form, $this->request))->toBeTrue();
        $other = new DuplicateSubmissionStrategy($this->store, 'b:contact', ['email', 'message']);
        expect($other->detect($this->form, $this->request))->toBeFalse();
        Carbon::setTestNow($now->copy()->addSeconds(61));
        expect($rule->detect($this->form, $this->request))->toBeFalse();
    } finally {
        Carbon::setTestNow();
    }
});

test('Rate limits count each client and form scope separately', function () {
    $rule = new RateLimitStrategy($this->store, 'a:contact', 2, 3600);
    $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.1']);
    expect($rule->detect($this->form, $request))->toBeFalse()
        ->and($rule->detect($this->form, $request))->toBeFalse()
        ->and($rule->detect($this->form, $request))->toBeTrue();
    $other = new RateLimitStrategy($this->store, 'b:contact', 2, 3600);
    expect($other->detect($this->form, $request))->toBeFalse();
    $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.2']);
    expect($rule->detect($this->form, $request))->toBeFalse();
});

test('Missing IP skips rate limits unless the application supplies a client identifier', function () {
    $rule = new RateLimitStrategy($this->store, 'contact', 1);
    $identified = new RateLimitStrategy($this->store, 'contact', 1, 3600, 'client-a');
    expect($rule->detect($this->form, $this->request))->toBeFalse()
        ->and($rule->detect($this->form, $this->request))->toBeFalse()
        ->and($identified->detect($this->form, $this->request))->toBeFalse()
        ->and($identified->detect($this->form, $this->request))->toBeTrue();
});

test('Disposable addresses match host boundaries', function (string $email, bool $blocked) {
    $this->form->values = ['email' => $email];
    $rule = new DisposableEmailStrategy(['disposable.test']);
    expect($rule->detect($this->form, $this->request))->toBe($blocked);
})->with([
    ['user@DISPOSABLE.test', true],
    ['user@a.disposable.test', true],
    ['user@notdisposable.test', false],
    ['user@disposable.test.example', false],
    ['no address', false],
]);

test('Domain checks only inspect link hosts in selected fields', function (string $message, bool $blocked) {
    $this->form->values = ['other' => 'https://blocked.test', 'body' => $message];
    $rule = new SuspiciousDomainStrategy(['blocked.test'], ['body']);
    expect($rule->detect($this->form, $this->request))->toBe($blocked);
})->with([
    ['See https://safe.test and HTTP://Sub.Blocked.test:80/path', true],
    ['See www.blocked.test.', true],
    ['https://safe.test/blocked.test', false],
    ['https://blocked.test@safe.test', false],
    ['https://notblocked.test', false],
]);

test('Repeated content normalizes whitespace and case but skips short answers and arrays', function () {
    $rule = new RepeatedContentStrategy(['first', 'second', 'third']);
    $this->form->values = ['first' => 'Yes', 'second' => 'Yes', 'third' => 'Yes'];
    expect($rule->detect($this->form, $this->request))->toBeFalse();
    $this->form->values = ['first' => 'Übliche Antwort', 'second' => "übliche\nAntwort", 'third' => []];
    expect($rule->detect($this->form, $this->request))->toBeFalse();
    $this->form->values['third'] = '  ÜBLICHE    ANTWORT ';
    expect($rule->detect($this->form, $this->request))->toBeTrue();
});

test('Content patterns skip unrelated fields and keep raw text out of logs', function () {
    $rule = new ContentPatternStrategy(['~\bpromo\s+code\b~i'], ['body']);
    $this->form->values = ['other' => 'promo code', 'body' => ['promo code']];
    expect($rule->detect($this->form, $this->request))->toBeFalse();
    $this->form->values['body'] = 'PROMO code';
    expect($rule->detect($this->form, $this->request))->toBeTrue()->and($rule->getInfo())->toBe([]);
});

test('Invalid rules fail when configured', function () {
    expect(fn () => new ContentPatternStrategy(['~[~'], ['body']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RateLimitStrategy($this->store, '', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new FormTokenStrategy('short'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DisposableEmailStrategy(['https://invalid.test']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new RepeatedContentStrategy(['a', 'a'], 2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DuplicateSubmissionStrategy($this->store, 'a', []))->toThrow(InvalidArgumentException::class);
});
