<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

final class ContentPatternStrategy extends AbstractStrategy
{
    public function __construct(private array $patterns, private array $fields)
    {
        if (!$patterns || !$fields) {
            throw new \InvalidArgumentException('Provide patterns and fields.');
        }
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || @preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException('Invalid content pattern.');
            }
        }
    }

    public function detect(Form $form, Request $request): bool
    {
        foreach (array_intersect_key($form->getFieldValues(), array_flip($this->fields)) as $value) {
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            foreach ($this->patterns as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
