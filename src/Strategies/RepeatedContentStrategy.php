<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

final class RepeatedContentStrategy extends AbstractStrategy
{
    public function __construct(private array $fields, private int $threshold = 3, private int $minLength = 12)
    {
        if ($threshold < 2 || count(array_unique($fields)) < $threshold || $minLength < 1) {
            throw new \InvalidArgumentException('Choose enough distinct fields and a positive minimum length.');
        }
    }

    public function detect(Form $form, Request $request): bool
    {
        $counts = [];
        foreach (array_intersect_key($form->getFieldValues(), array_flip($this->fields)) as $value) {
            if (!is_string($value)) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            if (mb_strlen($text, 'UTF-8') < $this->minLength) {
                continue;
            }

            $key = mb_strtolower($text, 'UTF-8');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($counts[$key] >= $this->threshold) {
                return true;
            }
        }

        return false;
    }
}
