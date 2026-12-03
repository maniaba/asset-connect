<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Asset;

use JsonSerializable;
use Maniaba\AssetConnect\Asset\Properties\AssetVariantProperty;
use Maniaba\AssetConnect\Asset\Properties\InternalProperty;
use Maniaba\AssetConnect\Asset\Properties\UserCustomProperty;
use Override;
use Stringable;

final readonly class AssetMetadata implements JsonSerializable, Stringable
{
    /**
     * @internal
     */
    public const string USER_CUSTOM_VERSION = 'user_custom_version';

    public UserCustomProperty $userCustom;
    public InternalProperty $internal;
    public AssetVariantProperty $assetVariant;

    public function __construct(array $metadata = [])
    {
        $this->userCustom   = UserCustomProperty::create($metadata);
        $this->internal     = InternalProperty::create($metadata);
        $this->assetVariant = AssetVariantProperty::create($metadata);
        $this->userCustom->restoreVersion((string) ($metadata[self::USER_CUSTOM_VERSION] ?? '0'));
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            ...$this->userCustom->jsonSerialize(),
            ...$this->internal->jsonSerialize(),
            ...$this->assetVariant->jsonSerialize(),
            self::USER_CUSTOM_VERSION => $this->userCustom->getVersion(),
        ];
    }

    #[Override]
    public function __toString(): string
    {
        return json_encode($this->jsonSerialize(), JSON_THROW_ON_ERROR);
    }
}
