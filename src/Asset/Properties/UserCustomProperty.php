<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Asset\Properties;

use InvalidArgumentException;
use Override;

final class UserCustomProperty extends BaseProperty
{
    public const string VERSION = 'version';

    #[Override]
    public static function getName(): string
    {
        return 'user_custom';
    }

    public function getVersion(): string
    {
        $version = $this->get(self::VERSION);

        return is_numeric($version) ? (string) $version : '0';
    }

    #[Override]
    public function getAll(): array
    {
        $properties = parent::getAll();
        unset($properties[self::VERSION]);

        return $properties;
    }

    #[Override]
    public function set(string $key, mixed $value): void
    {
        if ($key === self::VERSION) {
            throw new InvalidArgumentException('The custom property version is read-only.');
        }

        parent::set($key, $value);
    }

    #[Override]
    public function remove(string $key): void
    {
        if ($key === self::VERSION) {
            throw new InvalidArgumentException('The custom property version is read-only.');
        }

        parent::remove($key);
    }

    /**
     * @internal
     */
    public function setVersion(string $version): void
    {
        parent::set(self::VERSION, $version);
    }

    /**
     * @internal
     */
    public static function nextVersion(string $previous = '0'): string
    {
        return (string) max((int) (microtime(true) * 1_000_000), (int) $previous + 1);
    }
}
