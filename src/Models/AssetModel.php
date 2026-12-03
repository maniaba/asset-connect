<?php

declare(strict_types=1);

namespace Maniaba\AssetConnect\Models;

use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Entity\Entity;
use CodeIgniter\Validation\ValidationInterface;
use InvalidArgumentException;
use Maniaba\AssetConnect\Asset\Asset;
use Maniaba\AssetConnect\Asset\AssetMetadata;
use Maniaba\AssetConnect\Asset\Interfaces\AssetCollectionDefinitionInterface;
use Maniaba\AssetConnect\Config\Asset as AssetConfig;
use Maniaba\AssetConnect\Exceptions\CustomPropertyConflictException;
use Maniaba\AssetConnect\Traits\UseAssetConnectTrait;
use Override;
use RuntimeException;
use Throwable;

/**
 * @method Asset|list<Asset>|null find($id = null)
 * @method list<Asset>            findAll(int $limit = 0, int $offset = 0)
 * @method Asset|null             first()
 *
 * @property-read string              $createdField
 * @property-read string              $deletedField
 * @property-read string              $primaryKey
 * @property-read class-string<Asset> $returnType
 * @property-read string              $updatedField
 * @property-read bool                $useSoftDeletes
 * @property-read bool                $useTimestamps
 */
class AssetModel extends BaseModel
{
    private const string METADATA_COLUMN             = 'metadata';
    private const string USER_CUSTOM_METADATA_OBJECT = 'user_custom';

    private ?Asset $versionedAsset = null;
    protected $allowedFields       = [
        'entity_type', 'entity_id', 'collection', 'storage', 'name', 'file_name', 'mime_type', 'size', 'path', 'order', 'metadata', 'created_at', 'updated_at', 'deleted_at',
    ];
    protected $useSoftDeletes  = true;
    protected $useTimestamps   = true;
    protected $dateFormat      = 'datetime';
    protected $createdField    = 'created_at';
    protected $updatedField    = 'updated_at';
    protected $deletedField    = 'deleted_at';
    protected $returnType      = Asset::class;
    protected $validationRules = [
        'entity_type' => 'required|alpha_dash|max_length[32]',
        'entity_id'   => 'required|integer',
        'collection'  => 'required|alpha_dash|max_length[32]',
        'storage'     => 'required|alpha_dash|max_length[20]',
        'name'        => 'permit_empty|max_length[255]',
        'file_name'   => 'permit_empty|max_length[255]',
        'mime_type'   => 'permit_empty|max_length[255]',
        'size'        => 'required|integer',
        'path'        => 'required|max_length[1020]',
        'order'       => 'permit_empty|integer',
        'metadata'    => 'permit_empty|valid_json|max_length[65535]',
    ];

    /**
     * Constructor, we make it final to prevent overriding the constructor
     * and ensure that the model is always initialized with the correct database connection and validation instance in the AssetModel::init() method.
     *
     * @param ConnectionInterface|null $db         Database connection instance
     * @param ValidationInterface|null $validation Validation instance
     */
    final public function __construct(?ConnectionInterface $db = null, ?ValidationInterface $validation = null)
    {
        parent::__construct($db, $validation);
    }

    #[Override]
    protected function setConfigTableName(): string
    {
        return 'assets';
    }

    #[Override]
    public function insert($row = null, bool $returnID = true)
    {
        if (! $row instanceof Asset) {
            return parent::insert($row, $returnID);
        }

        $properties = $row->metadata->userCustom;
        $previous   = $properties->getVersion();
        $properties->restoreVersion(self::nextVersion($previous));
        $result = false;

        try {
            return $result = parent::insert($row, $returnID);
        } finally {
            if ($result === false) {
                $properties->restoreVersion($previous);
            }
        }
    }

    #[Override]
    public function update($id = null, $row = null): bool
    {
        $previous = $this->versionedAsset;
        $target   = is_array($id) && count($id) === 1 ? reset($id) : $id;

        $asset = $row instanceof Asset && $row->id > 0 ? $row : null;
        if ($asset !== null && $id !== null
            && ((! is_int($target) && ! is_string($target)) || (string) $target !== (string) $asset->id)
        ) {
            throw new InvalidArgumentException('An asset object can only update its own record.');
        }

        $this->versionedAsset = $asset;

        try {
            return parent::update($asset->id ?? $id, $row);
        } finally {
            $this->versionedAsset     = $previous;
            $this->tempAllowCallbacks = $this->allowCallbacks;
        }
    }

    #[Override]
    protected function doUpdate($id = null, $row = null): bool
    {
        $asset = $this->versionedAsset;
        if ($asset === null || ! isset($row[self::METADATA_COLUMN])) {
            return parent::doUpdate($id, $row);
        }

        $properties                                   = $asset->metadata->userCustom;
        $expected                                     = $properties->getVersion();
        $version                                      = self::nextVersion($expected);
        $metadata                                     = json_decode($row[self::METADATA_COLUMN], true, 512, JSON_THROW_ON_ERROR);
        $metadata[AssetMetadata::USER_CUSTOM_VERSION] = $version;
        $row[self::METADATA_COLUMN]                   = json_encode($metadata, JSON_THROW_ON_ERROR);

        $builder = $this->builder();
        $this->groupUpdateConditions($builder);
        $builder->where($this->versionExpression(), $expected);
        $builder->where($this->table . '.' . $this->deletedField);

        if (! parent::doUpdate($id, $row)) {
            return false;
        }

        if ($this->db->affectedRows() === 0) {
            throw new CustomPropertyConflictException();
        }

        $properties->restoreVersion($version);

        return true;
    }

    private static function nextVersion(string $previous): string
    {
        return (string) max((int) (microtime(true) * 1_000_000), (int) $previous + 1);
    }

    private function versionExpression(): string
    {
        $column = $this->db->protectIdentifiers($this->table . '.' . self::METADATA_COLUMN, false, true);
        $source = "NULLIF({$column}, '')";
        $key    = AssetMetadata::USER_CUSTOM_VERSION;
        $path   = '$.' . $key;

        $version = match ($this->getDatabasePlatform()) {
            'MySQLi'         => "JSON_UNQUOTE(JSON_EXTRACT({$source}, '{$path}'))",
            'Postgre'        => "CAST({$source} AS JSONB) ->> '{$key}'",
            'SQLite3'        => "CAST(JSON_EXTRACT({$source}, '{$path}') AS TEXT)",
            'SQLSRV', 'OCI8' => "JSON_VALUE({$source}, '{$path}')",
            default          => throw new RuntimeException('Unsupported database platform for asset version checks.'),
        };

        return "COALESCE({$version}, '0')";
    }

    /**
     * @psalm-suppress InaccessibleProperty The closure runs inside BaseBuilder's scope.
     */
    private function groupUpdateConditions(BaseBuilder $builder): void
    {
        if ($builder->getCompiledQBWhere() === []) {
            return;
        }

        // Keep an existing OR from bypassing the version predicate.
        $group = Closure::bind(static function (BaseBuilder $builder): void {
            array_unshift($builder->QBWhere, ['condition' => '(', 'escape' => false]);
            $builder->QBWhere[] = ['condition' => ')', 'escape' => false];
        }, null, BaseBuilder::class);
        $group($builder);
    }

    /**
     * Filter assets by name
     *
     * @param string $name The name to filter by
     */
    public function filterByName(string $name): self
    {
        return $this->where('name', $name);
    }

    /**
     * Filter assets by file name
     *
     * @param string $fileName The file name to filter by
     */
    public function filterByFileName(string $fileName): self
    {
        return $this->where('file_name', $fileName);
    }

    /**
     * Filter assets by MIME type
     *
     * @param string $mimeType The MIME type to filter by
     */
    public function filterByMimeType(string $mimeType): self
    {
        return $this->where('mime_type', $mimeType);
    }

    /**
     * Filter assets by size
     *
     * @param int    $size     The size to filter by
     * @param string $operator Comparison operator (=, >, <, >=, <=)
     */
    public function filterBySize(int $size, string $operator = '='): self
    {
        return $this->where('size ' . $operator, $size);
    }

    /**
     * Filter assets by path
     *
     * @param string $path The path to filter by
     */
    public function filterByPath(string $path): self
    {
        return $this->where('path', $path);
    }

    /**
     * Filter assets by storage disk name
     *
     * @param string $storage The configured storage disk name
     */
    public function filterByStorage(string $storage): self
    {
        return $this->where('storage', $storage);
    }

    /**
     * Filter assets by order
     *
     * @param int $order The order to filter by
     */
    public function filterByOrder(int $order): self
    {
        return $this->where('order', $order);
    }

    /**
     * Get the current database platform/driver
     *
     * CodeIgniter 4 supports multiple database drivers:
     * - MySQLi
     * - Postgre
     * - SQLite3
     * - SQLSRV
     * - OCI8 (Oracle)
     *
     * @return string The database platform/driver name
     */
    protected function getDatabasePlatform(): string
    {
        return $this->db->getPlatform();
    }

    private function customPropertyJsonPath(string $key): string
    {
        return '$.' . self::USER_CUSTOM_METADATA_OBJECT . '.' . $key;
    }

    private function customPropertyPostgresPath(string $key): string
    {
        return '{' . self::USER_CUSTOM_METADATA_OBJECT . ',' . str_replace('.', ',', $key) . '}';
    }

    /**
     * Filter assets by properties (JSON column)
     *
     * This method adapts to different database drivers:
     * - MySQLi: Uses JSON_EXTRACT function
     * - Postgre: Uses the -> operator for JSON path navigation
     * - SQLite3: Uses json_extract function
     * - SQLSRV: Uses JSON_VALUE function
     * - Others: Falls back to LIKE comparison (less efficient)
     *
     * @param string $key      The JSON key to filter by (can use dot notation for nested properties)
     * @param mixed  $value    The value to filter by
     * @param string $operator Comparison operator (=, >, <, >=, <=, LIKE, etc.)
     */
    public function filterByProperty(string $key, $value, string $operator = '='): self
    {
        $platform = $this->getDatabasePlatform();

        // For nested properties, we need to construct the proper JSON path
        // Convert dot notation (e.g., 'user.name') to JSON path ($.user_custom.user.name)
        $jsonPath = $this->customPropertyJsonPath($key);

        switch ($platform) {
            case 'MySQLi':
                // MySQL syntax
                return $this->where('JSON_UNQUOTE(JSON_EXTRACT(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ")) {$operator}", $value);

            case 'Postgre':
                // PostgreSQL syntax
                return $this->where(self::METADATA_COLUMN . '#>>' . $this->db->escape($this->customPropertyPostgresPath($key)) . " {$operator}", $value);

            case 'SQLite3':
                // SQLite syntax
                return $this->where('json_extract(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ") {$operator}", $value);

            case 'SQLSRV':
                // SQL Server syntax
                return $this->where('JSON_VALUE(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ") {$operator}", $value);

            default:
                // Fallback to string-based comparison (less efficient but more compatible)
                return $this->where(self::METADATA_COLUMN . ' LIKE', '%"' . self::USER_CUSTOM_METADATA_OBJECT . '"%"' . $key . '":' . json_encode($value) . '%');
        }
    }

    /**
     * Filter assets by checking if a JSON property exists
     *
     * This method adapts to different database drivers:
     * - MySQLi: Uses JSON_CONTAINS_PATH function
     * - Postgre: Uses the ? operator to check for key existence
     * - SQLite3: Checks if json_extract result IS NOT NULL
     * - SQLSRV: Checks if JSON_VALUE result IS NOT NULL
     * - Others: Falls back to LIKE comparison (less efficient)
     *
     * @param string $key The JSON key to check for existence (can use dot notation for nested properties)
     */
    public function filterByPropertyExists(string $key): self
    {
        $platform = $this->getDatabasePlatform();

        // For nested properties, we need to construct the proper JSON path
        // Convert dot notation (e.g., 'user.name') to JSON path ($.user_custom.user.name)
        $jsonPath = $this->customPropertyJsonPath($key);

        switch ($platform) {
            case 'MySQLi':
                // MySQL syntax
                return $this->where('JSON_CONTAINS_PATH(' . self::METADATA_COLUMN . ", 'one', " . $this->db->escape($jsonPath) . ') = 1');

            case 'Postgre':
                // PostgreSQL syntax
                return $this->where(self::METADATA_COLUMN . '#>' . $this->db->escape($this->customPropertyPostgresPath($key)) . ' IS NOT NULL');

            case 'SQLite3':
                // SQLite syntax
                return $this->where('json_type(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ') IS NOT NULL');

            case 'SQLSRV':
                // SQL Server syntax
                return $this->where('JSON_VALUE(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ') IS NOT NULL');

            default:
                // Fallback to string-based comparison (less efficient but more compatible)
                return $this->where(self::METADATA_COLUMN . ' LIKE', '%"' . self::USER_CUSTOM_METADATA_OBJECT . '"%"' . $key . '"%');
        }
    }

    /**
     * Filter assets by JSON array containing a specific value
     *
     * This method adapts to different database drivers:
     * - MySQLi: Uses JSON_CONTAINS with JSON_EXTRACT
     * - Postgre: Uses the @> operator for JSON containment
     * - SQLite3: Limited support, falls back to LIKE comparison
     * - SQLSRV: Uses JSON_QUERY with LIKE comparison
     * - Others: Falls back to LIKE comparison (less efficient)
     *
     * @param string $arrayKey The JSON array key (can use dot notation for nested arrays)
     * @param mixed  $value    The value to check for in the array
     */
    public function filterByPropertyContains(string $arrayKey, $value): self
    {
        $platform     = $this->getDatabasePlatform();
        $encodedValue = json_encode($value);

        // For nested properties, we need to construct the proper JSON path
        // Convert dot notation (e.g., 'user.tags') to JSON path ($.user_custom.user.tags)
        $jsonPath = $this->customPropertyJsonPath($arrayKey);

        switch ($platform) {
            case 'MySQLi':
                // MySQL syntax
                return $this->where('JSON_CONTAINS(JSON_EXTRACT(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . '), ' . $this->db->escape($encodedValue) . ')');

            case 'Postgre':
                // PostgreSQL syntax
                return $this->where(self::METADATA_COLUMN . '#>' . $this->db->escape($this->customPropertyPostgresPath($arrayKey)) . ' @> ' . $this->db->escape($encodedValue) . '::jsonb');

            case 'SQLite3':
                // SQLite syntax - limited support, fallback to string comparison
                return $this->where('json_extract(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ') LIKE', '%' . $value . '%');

            case 'SQLSRV':
                // SQL Server syntax
                return $this->where('JSON_QUERY(' . self::METADATA_COLUMN . ', ' . $this->db->escape($jsonPath) . ') LIKE', '%' . $value . '%');

            default:
                // Fallback to string-based comparison (less efficient but more compatible)
                return $this->where(self::METADATA_COLUMN . ' LIKE', '%"' . self::USER_CUSTOM_METADATA_OBJECT . '"%"' . $arrayKey . '"%' . $value . '%');
        }
    }

    /**
     * Filter assets by creation date
     *
     * @param string $date     The date to filter by (in format matching dateFormat)
     * @param string $operator Comparison operator (=, >, <, >=, <=)
     */
    public function filterByCreatedAt(string $date, string $operator = '='): self
    {
        return $this->where('created_at ' . $operator, $date);
    }

    /**
     * Filter assets by update date
     *
     * @param string $date     The date to filter by (in format matching dateFormat)
     * @param string $operator Comparison operator (=, >, <, >=, <=)
     */
    public function filterByUpdatedAt(string $date, string $operator = '='): self
    {
        return $this->where('updated_at ' . $operator, $date);
    }

    /**
     * Filter assets by name pattern (using LIKE)
     *
     * @param string $pattern The pattern to search for
     */
    public function filterByNameLike(string $pattern): self
    {
        return $this->like('name', $pattern);
    }

    /**
     * Filter assets by file name pattern (using LIKE)
     *
     * @param string $pattern The pattern to search for
     */
    public function filterByFileNameLike(string $pattern): self
    {
        return $this->like('file_name', $pattern);
    }

    /**
     * Filter assets by size range
     *
     * @param int $minSize The minimum size
     * @param int $maxSize The maximum size
     */
    public function filterBySizeRange(int $minSize, int $maxSize): self
    {
        return $this->where('size >=', $minSize)->where('size <=', $maxSize);
    }

    /**
     * Filter assets by date range
     *
     * @param string $startDate The start date (in format matching dateFormat)
     * @param string $endDate   The end date (in format matching dateFormat)
     * @param string $dateField The date field to filter by (created_at or updated_at)
     */
    public function filterByDateRange(string $startDate, string $endDate, string $dateField = 'created_at'): self
    {
        return $this->where($dateField . ' >=', $startDate)->where($dateField . ' <=', $endDate);
    }

    /**
     * Filter assets by collection
     *
     * @param AssetCollectionDefinitionInterface|class-string<AssetCollectionDefinitionInterface> $collection The collection to filter by
     */
    public function whereCollection(AssetCollectionDefinitionInterface|string $collection): self
    {
        /** @var AssetConfig $config */
        $config = config('Asset');

        try {
            $collectionKey = $config->getCollectionKey($collection);
        } catch (Throwable) {
            $collectionKey = null;
        }

        $this->where('collection', $collectionKey);

        return $this;
    }

    /**
     * Filter assets by entity type
     *
     * @param class-string<Entity&UseAssetConnectTrait>|Entity&UseAssetConnectTrait $entityType The entity type to filter by
     */
    public function whereEntityType(Entity|string $entityType): self
    {
        /** @var AssetConfig $config */
        $config = config('Asset');

        try {
            $entityTypeKey = $config->getEntityTypeKey($entityType);
        } catch (Throwable) {
            $entityTypeKey = null;
        }

        $this->where('entity_type', $entityTypeKey);

        return $this;
    }

    public static function init(bool $getShared = true, ?ConnectionInterface &$conn = null): AssetModel
    {
        $modelClass = config('Asset')->assetModel ?? static::class;

        // Validate that the model class is a valid AssetModel subclass
        if (! is_subclass_of($modelClass, self::class) && $modelClass !== self::class) {
            throw new RuntimeException('Asset model class must extend ' . self::class);
        }

        $model = model($modelClass, $getShared, $conn);

        // Ensure the model is an instance of AssetModel or a subclass of AssetModel
        if (! $model instanceof AssetModel && ! is_subclass_of($model, self::class)) {
            throw new RuntimeException('Asset model must be an instance of ' . self::class . ' or a subclass of it');
        }

        // Ensure the return type is Asset or a subclass of Asset
        if (! is_subclass_of($model->returnType, Asset::class) && $model->returnType !== Asset::class) {
            throw new RuntimeException('Asset model return type must be Asset or a subclass of Asset');
        }

        return $model;
    }
}
