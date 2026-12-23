<?php

namespace FideloSoftware\Spam\Exceptions;

use FideloSoftware\Spam\Contracts\Strategy;

class SpamDetectionException extends \RuntimeException {

	private $strategy;

	public function strategy(Strategy $strategy) {
		$this->message = 'Spam detected by strategy "'.get_class($strategy).'"';
		$this->strategy = $strategy;
		return $this;
	}

	public function getStrategy(): ?Strategy {
		return $this->strategy;
	}

}
