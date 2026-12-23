<?php

beforeEach(function () {
	$this->form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);

	$this->strategy = Mockery::mock(\FideloSoftware\Spam\Strategies\AbstractStrategy::class);
});

test('Banned false', function() {

	$maxAttempts = \FideloSoftware\Spam\SpamShield::MAX_ATTEMPTS;

	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$store->shouldReceive('get')->once()->andReturn($maxAttempts - 1);

	$request = Mockery::mock(\Illuminate\Http\Request::class);
	$request->shouldReceive('exists')->with('X-Originating-IP')->once()->andReturn(false);
	$request->shouldReceive('ip')->once()->andReturn('testing');

	$banned = \FideloSoftware\Spam\SpamShield::isBanned($store, $request);

	$this->assertFalse($banned);
});

test('Banned true', function() {

	$maxAttempts = \FideloSoftware\Spam\SpamShield::MAX_ATTEMPTS;

	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$store->shouldReceive('get')->once()->andReturn($maxAttempts + 1);

	$request = Mockery::mock(\Illuminate\Http\Request::class);
	$request->shouldReceive('exists')->with('X-Originating-IP')->once()->andReturn(false);
	$request->shouldReceive('ip')->once()->andReturn('testing');

	$banned = \FideloSoftware\Spam\SpamShield::isBanned($store, $request);

	$this->assertTrue($banned);
});

test('Banned exception', function() {

	$maxAttempts = \FideloSoftware\Spam\SpamShield::MAX_ATTEMPTS;

	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$store->shouldReceive('get')->atLeast()->once()->andReturn($maxAttempts + 1);
	$store->shouldReceive('put')->atLeast()->once()->andReturn(null);

	$request = Mockery::mock(\Illuminate\Http\Request::class);
	$request->shouldReceive('exists')->with('X-Originating-IP')->once()->andReturn(false);
	$request->shouldReceive('ip')->atLeast()->once()->andReturn('testing');

	$spamShield = new \FideloSoftware\Spam\SpamShield([], $store);
	$spamShield->detect($this->form, $request);

})->throws(\FideloSoftware\Spam\Exceptions\BannedException::class);

test('Detect no spam', function () {
	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$request = new \Illuminate\Http\Request();
	$this->strategy->shouldReceive('detect')->once()->with($this->form, $request)->andReturn(false);
	$this->strategy->shouldReceive('cleanUp')->once()->with($this->form);

	$spamShield = new \FideloSoftware\Spam\SpamShield([$this->strategy], $store);
	expect($spamShield->detect($this->form, $request))->toBeNull();
	$this->strategy->shouldHaveReceived('cleanUp')->once();
});

test('Detect spam', function() {

	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$store->shouldReceive('get')->atLeast()->once()->andReturn(0);
	$store->shouldReceive('put')->atLeast()->once()->andReturn(null);

	$request = Mockery::mock(\Illuminate\Http\Request::class);
	$request->shouldReceive('exists')->with('X-Originating-IP')->once()->andReturn(false);
	$request->shouldReceive('ip')->atLeast()->once()->andReturn('testing');

	$this->strategy->shouldReceive('detect')->atLeast()->once()->andReturn(true);
	$this->strategy->shouldReceive('cleanUp')->atLeast()->once()->andReturn(null);

	$spamShield = new \FideloSoftware\Spam\SpamShield([$this->strategy], $store);
	$spamShield->detect($this->form, $request);

})->throws(\FideloSoftware\Spam\Exceptions\SpamDetectionException::class);

test('Only the resolved client IP determines the ban key', function () {
	$request = \Illuminate\Http\Request::create('/', 'POST', ['X-Originating-IP' => '192.0.2.3'], [], [], [
		'REMOTE_ADDR' => '192.0.2.1',
	]);
	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	$store->shouldReceive('get')->with('spamshield_attempts_192.0.2.1')->andReturn(5);
	$store->shouldReceive('put')->with('spamshield_attempts_192.0.2.1', 6, 86400)->once();
	$this->strategy->shouldReceive('detect')->andReturn(true);
	$this->strategy->shouldReceive('cleanUp');

	$shield = new \FideloSoftware\Spam\SpamShield([$this->strategy], $store);
	expect(fn () => $shield->detect($this->form, $request))
		->toThrow(\FideloSoftware\Spam\Exceptions\SpamDetectionException::class);
	$store->shouldHaveReceived('put')->once();
});

test('A form field cannot supply a missing client IP', function () {
	$request = new \Illuminate\Http\Request(['X-Originating-IP' => '192.0.2.3']);
	$store = Mockery::mock(\Illuminate\Contracts\Cache\Store::class);
	expect(\FideloSoftware\Spam\SpamShield::isBanned($store, $request))->toBeFalse();
});
