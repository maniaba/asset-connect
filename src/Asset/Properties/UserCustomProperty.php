<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Asset\Properties;

use InvalidArgumentException;
use Override;

final class UserCustomProperty extends BaseProperty
{
    private string $version = '0';

    #[Override]
    public static function getName(): string
    {
        return 'user_custom';
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    #[Override]
    public function set(string $key, mixed $value): void
    {
        $this->assertWritable($key);
        parent::set($key, $value);
    }

    #[Override]
    public function remove(string $key): void
    {
        $this->assertWritable($key);
        parent::remove($key);
    }

    /**
     * @internal
     */
    public function restoreVersion(string $version): void
    {
        $this->version = $version;
    }

    private function assertWritable(string $key): void
    {
        if ($key === 'version') {
            throw new InvalidArgumentException('The custom property version is read-only.');
        }
    }
}
