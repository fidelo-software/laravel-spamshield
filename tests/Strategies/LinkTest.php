<?php

beforeEach(function () {
	$this->request = new \Illuminate\Http\Request();
});

test('Link - Detect false (no link used)', function () {

	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->atLeast()->once()->andReturn(['name' => 'John Smith']);

	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(0, ['name']);
	$detected = $strategy->detect($form, $this->request);

	$this->assertFalse($detected);
});

test('Link - Detect true (link used - no links allowed)', function () {

	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->atLeast()->once()->andReturn(['name' => 'https://fidelo.com']);

	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(0, ['name']);
	$detected = $strategy->detect($form, $this->request);

	$this->assertTrue($detected);
});

test('Link - Detect false (link used - one link allowed)', function () {

	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->atLeast()->once()->andReturn(['name' => 'https://fidelo.com']);

	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(1, ['name']);
	$detected = $strategy->detect($form, $this->request);

	$this->assertFalse($detected);
});

test('Link - Detect false (link used multiple fields - one link allowed)', function () {

	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->atLeast()->once()->andReturn(['name' => 'https://fidelo.com', 'comment' => 'https://fidelo.com']);

	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(1, ['name']);
	$detected = $strategy->detect($form, $this->request);

	$this->assertFalse($detected);
});

test('Link - Detect true (link used - one link allowed)', function () {

	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->atLeast()->once()->andReturn(['name' => 'https://fidelo.com', 'comment' => 'https://fidelo.com']);

	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(1, ['*']);
	$detected = $strategy->detect($form, $this->request);

	$this->assertTrue($detected);
});

test('Link checks all fields with wildcard and caseInsensitive and ignores URL fields', function () {
	$form = Mockery::mock(\FideloSoftware\Spam\Contracts\Form::class);
	$form->shouldReceive('getFieldValues')->andReturn([
		'message' => 'HTTPS://example.org',
		'url' => 'https://example.org',
	]);
	$strategy = new \FideloSoftware\Spam\Strategies\LinkStrategy(0, ['*'], caseInsensitive: true);
	expect($strategy->detect($form, $this->request))->toBeTrue()
		->and($strategy->getInfo())->toBe(['message' => 1]);
});
