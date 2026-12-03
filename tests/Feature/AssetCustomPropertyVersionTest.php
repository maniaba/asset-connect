<?php

declare(strict_types=1);

namespace Tests\Feature;

use InvalidArgumentException;
use Maniaba\AssetConnect\Asset\Asset;
use Maniaba\AssetConnect\Exceptions\CustomPropertyConflictException;
use Maniaba\AssetConnect\Models\AssetModel;
use Tests\Support\AssetCollections\FakeDocumentCollection;
use Tests\Support\AssetConnectFeatureTestCase;

/**
 * @internal
 */
final class AssetCustomPropertyVersionTest extends AssetConnectFeatureTestCase
{
    public function testAnOlderVersionRejectsTheEntireSave(): void
    {
        $first   = $this->createAsset();
        $second  = $this->reload($first);
        $version = $first->getCustomPropertiesVersion();

        $this->assertGreaterThan(0, (int) $version);
        $this->assertSame($version, $second->getCustomPropertiesVersion());
        $this->assertTrue($first->setCustomProperty('title', 'First')->save());
        $this->assertGreaterThan((int) $version, (int) $first->getCustomPropertiesVersion());

        $second->name = 'Stale rename';
        $second->setCustomProperty('description', 'Stale edit');

        try {
            $second->saveWithCustomPropertiesVersion($version);
            $this->fail('Expected a stale asset version conflict.');
        } catch (CustomPropertyConflictException $exception) {
            $this->assertSame(409, $exception->getCode());
        }

        $stored = $this->reload($first);
        $this->assertSame(['title' => 'First'], $stored->getCustomProperties());
        $this->assertSame($first->name, $stored->name);
        $this->assertSame($first->getCustomPropertiesVersion(), $stored->getCustomPropertiesVersion());
        $this->assertSame($version, $second->getCustomPropertiesVersion());
    }

    public function testASubmittedVersionIsCheckedEvenAfterReloadingTheAsset(): void
    {
        $asset   = $this->createAsset();
        $version = $asset->getCustomPropertiesVersion();

        $this->assertTrue($asset->setCustomProperty('title', 'Saved')->saveWithCustomPropertiesVersion($version));

        $fresh = $this->reload($asset);
        $fresh->setCustomProperty('title', 'Outdated form');

        $this->expectException(CustomPropertyConflictException::class);
        $fresh->saveWithCustomPropertiesVersion($version);
    }

    public function testLegacyAssetAcquiresAVersionOnItsFirstWrite(): void
    {
        $asset = $this->createAsset();
        $model = AssetModel::init(false);
        $this->assertTrue($model->update($asset->id, ['metadata' => '{"user_custom":{"title":"Legacy"}}']));

        $old = $this->reload($asset);
        $this->assertSame('0', $old->getCustomPropertiesVersion());
        $this->assertSame('Legacy', $old->getCustomProperty('title'));
        $this->assertTrue($old->setCustomProperty('title', 'Migrated')->saveWithCustomPropertiesVersion('0'));
        $this->assertGreaterThan(0, (int) $old->getCustomPropertiesVersion());

        $this->assertSame($old->getCustomPropertiesVersion(), $this->reload($old)->getCustomPropertiesVersion());
    }

    public function testAssetModelKeepsTheVersionGuardWithAnOrFilter(): void
    {
        $asset = $this->createAsset();
        $stale = $this->reload($asset);
        $this->assertTrue($asset->setCustomProperty('title', 'Saved')->save());

        $this->expectException(CustomPropertyConflictException::class);
        AssetModel::init(false)
            ->where('id', $asset->id)
            ->orWhere('name', $asset->name)
            ->update($stale->id, $stale->setCustomProperty('title', 'Stale'));
    }

    public function testTheVersionCannotBeSetAsACustomProperty(): void
    {
        $asset = $this->createAsset();

        $this->expectException(InvalidArgumentException::class);
        $asset->setCustomProperty('version', '123');
    }

    private function createAsset(): Asset
    {
        return $this->createFakeEntity()
            ->addAsset($this->createSourceFile('versioned.txt', 'versioned asset'))
            ->usingFileName('versioned.txt')
            ->preservingOriginal()
            ->toAssetCollection(FakeDocumentCollection::class);
    }

    private function reload(Asset $asset): Asset
    {
        $stored = AssetModel::init(false)->find($asset->id);
        $this->assertInstanceOf(Asset::class, $stored);

        return $stored;
    }
}
