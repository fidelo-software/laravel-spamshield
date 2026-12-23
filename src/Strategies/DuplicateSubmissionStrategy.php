<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;
use FideloSoftware\Spam\Contracts\ContextualStrategy;
use FideloSoftware\Spam\Detection\DetectionContext;
use Illuminate\Contracts\Cache\Store;

final class DuplicateSubmissionStrategy extends AbstractStrategy implements ContextualStrategy
{
	public function __construct(
		private Store $store,
		private string $scope,
		private array $fields,
		private int $seconds = 300
	) {
		if (trim($scope) === '' || !$fields || $seconds < 1) {
			throw new \InvalidArgumentException('Provide a scope, identifying fields and a positive lifetime.');
		}
	}

	public function detect(Form $form, Request $request): bool
	{
		return $this->evaluate(new DetectionContext($form, $request, null, false));
	}

	public function evaluate(DetectionContext $context): bool
	{
		$values = $context->form->getFieldValues();
		$selected = [];
		foreach ($this->fields as $field) {
			$value = $values[$field] ?? null;
			if (!is_string($value) || trim($value) === '') {
				return false;
			}
			$selected[$field] = trim($value);
		}

		ksort($selected);
		$key = $context->cachePrefix . 'spamshield:duplicate:' . hash('sha256', serialize([$this->scope, $selected]));
		if ($context->readOnly) {
			return $this->store->get($key) !== null;
		}
		if (method_exists($this->store, 'add') && $this->store->add($key, 1, $this->seconds)) {
			return false;
		}
		if ($this->store->get($key) !== null) {
			return true;
		}

		$this->store->put($key, 1, $this->seconds);
		return false;
	}
}
