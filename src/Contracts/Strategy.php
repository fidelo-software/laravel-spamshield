<?php

namespace FideloSoftware\Spam\Contracts;

use Illuminate\Http\Request;

interface Strategy
{
	public function detect(Form $form, Request $request): bool;
}
