<?php

namespace FideloSoftware\Spam\Strategies;

final class SuspiciousDomainStrategy extends DomainStrategy
{
    protected function hosts(string $value): iterable
    {
        preg_match_all('~\b(?:https?://|ftp://|www\.)[^\s<>"\']+~i', $value, $matches);
        foreach ($matches[0] as $url) {
            if (stripos($url, 'www.') === 0) {
                $url = 'https://' . $url;
            }
            $host = parse_url(rtrim($url, '.,;!?)'), PHP_URL_HOST);
            if (is_string($host)) {
                yield $host;
            }
        }
    }
}
