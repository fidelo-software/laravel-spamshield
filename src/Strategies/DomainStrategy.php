<?php

namespace FideloSoftware\Spam\Strategies;

use FideloSoftware\Spam\Contracts\Form;
use Illuminate\Http\Request;

/** @internal Shared matching for exact hosts and their subdomains. */
abstract class DomainStrategy extends AbstractStrategy
{
    private array $domains = [];

    public function __construct(array $domains, private array $fields)
    {
        if (!$domains || !$fields) {
            throw new \InvalidArgumentException('Provide domains and fields.');
        }
        foreach ($domains as $domain) {
            $host = strtolower(rtrim(trim($domain), '.'));
            if (!str_contains($host, '.') || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw new \InvalidArgumentException('Expected a domain name without a scheme or path.');
            }
            $this->domains[$host] = true;
        }
    }

    final public function detect(Form $form, Request $request): bool
    {
        foreach (array_intersect_key($form->getFieldValues(), array_flip($this->fields)) as $value) {
            if (!is_string($value)) {
                continue;
            }
            foreach ($this->hosts(trim($value)) as $host) {
                $host = strtolower(rtrim($host, '.'));
                if (strlen($host) > 253) {
                    continue;
                }
                while (str_contains($host, '.')) {
                    if (isset($this->domains[$host])) {
                        return true;
                    }
                    $host = substr($host, strpos($host, '.') + 1);
                }
            }
        }

        return false;
    }

    abstract protected function hosts(string $value): iterable;
}
