<?php

namespace FideloSoftware\Spam\Contracts;

use Illuminate\Http\Request;

interface InitializesForm
{
	public function onload(Form $form, Request $request): void;
}
