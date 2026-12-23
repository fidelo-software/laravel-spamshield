<?php

namespace FideloSoftware\Spam\Contracts;

interface RendersHtml
{
	public function html(Form $form): string;
}
