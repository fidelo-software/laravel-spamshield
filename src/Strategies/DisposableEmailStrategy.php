<?php

namespace FideloSoftware\Spam\Strategies;

final class DisposableEmailStrategy extends DomainStrategy
{
    public function __construct(array $domains, array $fields = ['email'])
    {
        parent::__construct($domains, $fields);
    }

    protected function hosts(string $value): iterable
    {
        $at = strrpos($value, '@');
        if ($at !== false && $at > 0) {
            yield substr($value, $at + 1);
        }
    }
}
