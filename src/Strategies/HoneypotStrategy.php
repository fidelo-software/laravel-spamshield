<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Honeypot
 *
 * Include number of hidden input fields that will be filled by bots but not by users.
 */
class HoneypotStrategy extends AbstractStrategy {

	private $numberOfFields;
	private bool $detectZero = false;

	private $attrPool = [
		'contact_me_by_fax', 'additional_information_about_me', 'my_detail_number', 'information_field',
		'my_allergies', 'contact_field', 'additional_data_about_me', 'my_private_field',
		// to be continued
	];

	public function __construct(int $numberOfFields = 3, array $attrPool = [], bool $detectZero = false) {
		$this->detectZero = $detectZero;
		$this->numberOfFields = max(0, $numberOfFields);
		if (!empty($attrPool)) {
			$this->attrPool = array_values(array_unique($attrPool));
		}
	}

	public function getAttributePool(): array {
		return $this->attrPool;
	}

	public function html(Form $form): string {

		$fieldNames = $this->generateRandomAttrArray($this->numberOfFields);

		$html = '';
		// Include defined number of fields as input fields.
		foreach($fieldNames as $nameAttr) {
			$escapedName = htmlspecialchars($nameAttr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$html .= sprintf('
				<div class="">
					<label for="%s">This part isn’t meant for you. Just sk<!-- nope -->ip it.</label>
					<input type="text" name="%s" id="%s" value="" tabindex="-1" autocapitalize="off" autocomplete="off" autocorrect="off" spellcheck="false" aria-hidden="true" placeholder="Please enter" />
				</div>', $escapedName, $escapedName, $escapedName);
		}

		return $html;
	}

	public function detect(Form $form, Request $request): bool {

		$this->log = [];
		// Check if one of the hidden input fields is filled with value so that we can assume it was filled by bot.
		$found = (new Collection($this->attrPool))
			->first(function($nameAttr) use ($request) {
				$value = $request->input($nameAttr);
				return !empty($value) || ($this->detectZero && ($value === '0' || $value === 0));
			});

		if($found !== null) {
			$this->info(['attr' => $found]);
			return true;
		}

		return false;
	}

	/**
	 * Generates a random array with unique attributes from attributes pool.
	 *
	 * @param int $count
	 * @return array
	 * @throws \Exception
	 */
	private function generateRandomAttrArray(int $count): array {

		$pool = array_values(array_unique($this->attrPool));
		$limit = min(max(0, $count), count($pool));
		for ($i = 0; $i < $limit; ++$i) {
			$index = random_int($i, count($pool) - 1);
			[$pool[$i], $pool[$index]] = [$pool[$index], $pool[$i]];
		}

		return array_slice($pool, 0, $limit);
	}

}
