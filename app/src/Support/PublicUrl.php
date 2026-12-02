<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The app's canonical absolute origin (settings `public_url`), for every link
 * that leaves the request: emailed magic links and resume links, SumUp
 * return_urls. Never build those from the request's Host header — a forged
 * Host would make the club email a genuine login token pointing at an
 * attacker's site.
 */
final class PublicUrl
{
    private readonly string $base;

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
    }

    public function base(): string
    {
        return $this->base;
    }

    /** @param string $path absolute path starting with '/' */
    public function to(string $path): string
    {
        return $this->base . $path;
    }
}
