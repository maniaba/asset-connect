<?php

declare(strict_types=1);

namespace Tests\Support\Models;

use Maniaba\AssetConnect\Asset\Asset;
use Maniaba\AssetConnect\Models\AssetModel;
use Override;

final class CustomSaveAssetModel extends AssetModel
{
    #[Override]
    public function save($row): bool
    {
        if ($row instanceof Asset && $row->id > 0) {
            $row->name = 'Saved by custom model';
        }

        return parent::save($row);
    }
}
