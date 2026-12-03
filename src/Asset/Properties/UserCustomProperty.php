<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Asset\Properties;

use InvalidArgumentException;
use Override;

final class UserCustomProperty extends BaseProperty
{
    public const string VERSION = '_asset_metadata_version_';

    #[Override]
    public static function getName(): string
    {
        return 'user_custom';
    }

    public function getVersion(): int
    {
        $version = $this->get(self::VERSION);

        return is_numeric($version) ? (int) $version : 0;
    }

    #[Override]
    public function getAll(): array
    {
        $properties = parent::getAll();
        unset($properties[self::VERSION]);

        return $properties;
    }

    public function getAllWithVersion(): array
    {
        return $this->getAll() + [self::VERSION => $this->getVersion()];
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
    public function setVersion(int $version): void
    {
        parent::set(self::VERSION, $version);
    }
}
