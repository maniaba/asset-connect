<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Events\Events;
use Maniaba\AssetConnect\Asset\Asset;
use Maniaba\AssetConnect\Events\AssetCreated;
use Maniaba\AssetConnect\Events\AssetUpdated;
use Maniaba\AssetConnect\Exceptions\AssetException;
use Maniaba\AssetConnect\Models\AssetModel;
use Tests\Support\AssetCollections\FakeDocumentCollection;
use Tests\Support\AssetConnectFeatureTestCase;
use Tests\Support\Models\CustomSaveAssetModel;

/**
 * @internal
 */
final class AssetSaveEventsTest extends AssetConnectFeatureTestCase
{
    public function testSaveDispatchesUpdatedEventForExistingAsset(): void
    {
        $entity = $this->createFakeEntity();
        $asset  = $entity->addAsset($this->createSourceFile('update-event.txt', 'update event'))
            ->usingFileName('update-event.txt')
            ->preservingOriginal()
            ->toAssetCollection(FakeDocumentCollection::class);

        $createdEvent = null;
        $updatedEvent = null;

        $this->resetAssetSaveEventListeners();

        Events::on(AssetCreated::name(), static function (AssetCreated $event) use (&$createdEvent): void {
            $createdEvent = $event;
        });
        Events::on(AssetUpdated::name(), static function (AssetUpdated $event) use (&$updatedEvent): void {
            $updatedEvent = $event;
        });

        try {
            $asset->name = 'Updated Event Document';

            $this->assertTrue($asset->save());

            $this->assertNotInstanceOf(AssetCreated::class, $createdEvent);
            $this->assertInstanceOf(AssetUpdated::class, $updatedEvent);
            $this->assertSame($asset->id, $updatedEvent->getAsset()->id);
        } finally {
            $this->resetAssetSaveEventListeners();
        }
    }

    public function testSaveRejectsAnOutdatedCustomPropertyVersion(): void
    {
        $this->assetConfig->assetModel = CustomSaveAssetModel::class;

        $asset = $this->createFakeEntity()
            ->addAsset($this->createSourceFile('version.txt', 'asset content'))
            ->usingFileName('version.txt')
            ->preservingOriginal()
            ->withCustomProperty('title', 'Original')
            ->toAssetCollection(FakeDocumentCollection::class);

        $version = $asset->metadata->userCustom->getVersion();
        $this->assertSame(1, $version);
        $this->assertTrue($asset->setCustomProperty('title', 'Current')->expectCustomPropertiesVersion($version)->save());

        $fresh = AssetModel::init(false)->find($asset->id);
        $this->assertInstanceOf(Asset::class, $fresh);
        $this->assertSame(2, $fresh->metadata->userCustom->getVersion());
        $this->assertSame(2, $fresh->getCustomProperty('__metadata_version__'));
        $this->assertSame($asset->metadata->userCustom->getVersion(), $fresh->metadata->userCustom->getVersion());

        $fresh->setCustomProperty('title', 'Outdated');

        try {
            $fresh->expectCustomPropertiesVersion($version)->save();
            $this->fail('Expected an asset version conflict.');
        } catch (AssetException $exception) {
            $this->assertSame(409, $exception->getCode());
        }

        $saved = AssetModel::init(false)->find($asset->id);
        $this->assertInstanceOf(Asset::class, $saved);
        $this->assertSame(['title' => 'Current'], $saved->getCustomProperties());
        $this->assertSame('Saved by custom model', $saved->name);

        $model = AssetModel::init(false);
        $this->assertTrue($model->save($asset->setCustomProperty('title', 'Next')->expectCustomPropertiesVersion(2)));
        $this->assertSame(3, $asset->metadata->userCustom->getVersion());
        $this->assertTrue($model->save($asset->setCustomProperty('title', 'Final')));
        $this->assertSame(4, $asset->metadata->userCustom->getVersion());
    }

    private function resetAssetSaveEventListeners(): void
    {
        Events::removeAllListeners(AssetCreated::name());
        Events::removeAllListeners(AssetUpdated::name());
    }
}
