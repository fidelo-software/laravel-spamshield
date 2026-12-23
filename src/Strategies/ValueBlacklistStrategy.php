<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

/**
 * Value-Blacklist
 *
 * Disallow specific values in form
 */
class ValueBlacklistStrategy extends AbstractStrategy {

	private $blacklist = [];
	private bool $strict = false;


	/**
	 * e.g.:
	 * $blacklist => [
	 * 		'name' => ['John', 'Doe'],
	 * 		'firstname' => 'John'
	 * ]
	 *
	 * @param array $blacklist
	 */
	public function __construct(array $blacklist, bool $strict = false) {
		$this->blacklist = $blacklist;
		$this->strict = $strict;
	}

	public function detect(Form $form, Request $request): bool {

		$values = $form->getFieldValues();

		$this->log = [];
		$matches = 0;
		foreach ($this->blacklist as $field => $forbidden) {
			$value = $values[$field] ?? ($this->strict ? null : '');
			if (!is_string($value)) {
				continue;
			}

			foreach (is_array($forbidden) ? $forbidden : [$forbidden] as $candidate) {
				$matchesValue = $this->strict
					? is_scalar($candidate) && $value === (string) $candidate
					: $value == $candidate;
				if ($matchesValue) {
					$matches++;
					break;
				}
			}
		}

		if ($matches > 0) {
			$this->info(['matches' => $matches]);
			return true;
		}

		return false;
	}

}
