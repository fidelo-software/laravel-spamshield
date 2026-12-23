<?php

namespace FideloSoftware\Spam\Contracts;

use FideloSoftware\Spam\Detection\DetectionContext;

interface ContextualStrategy extends Strategy
{
	public function evaluate(DetectionContext $context): bool;
}
