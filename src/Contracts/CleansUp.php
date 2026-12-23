<?php

namespace FideloSoftware\Spam\Contracts;

interface CleansUp
{
	public function cleanUp(Form $form): void;
}
