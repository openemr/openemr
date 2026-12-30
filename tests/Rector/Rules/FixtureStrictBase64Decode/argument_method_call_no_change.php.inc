<?php

namespace OpenEMR\Tests\Rector\Fixture;

final class Source
{
    public function decode(): ?string
    {
        $raw = base64_decode($this->encoded(), true);
        if ($raw === false) {
            return null;
        }

        return $raw;
    }

    private function encoded(): string
    {
        return 'YQ==';
    }
}
