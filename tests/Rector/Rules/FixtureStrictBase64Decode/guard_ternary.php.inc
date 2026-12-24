<?php

namespace OpenEMR\Tests\Rector\Fixture;

final class Decrypter
{
    public function decrypt(string $value): string|false
    {
        $raw = $value === '' ? '' : base64_decode($value, true);
        if ($raw === false) {
            $this->log('illegal characters in base64_encoded data');
            return false;
        }

        return $raw;
    }

    private function log(string $message): void
    {
    }
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

final class Decrypter
{
    public function decrypt(string $value): string|false
    {
        try {
            $raw = $value === '' ? '' : \ParagonIE\ConstantTime\Base64::decode($value, true);
        } catch (\RangeException) {
            $this->log('illegal characters in base64_encoded data');
            return false;
        }
        return $raw;
    }

    private function log(string $message): void
    {
    }
}
