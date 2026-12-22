<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Fixtures\ORM\Contracts\Alpha;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

/**
 * ORM contract fixture with an explicit plural table name.
 */
final class Record extends OModel {
    #[OPK(type: OField::NUMBER, incr: true)]
    public ?int $id = null;

    #[OField(type: OField::TEXT, nullable: false, max: 64)]
    public ?string $label = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Resolve the table selected by this model.
     *
     * @return string Explicit plural table name.
     */
    protected static function getTableName(): string {
        return 'orm_contract_records';
    }

    /**
     * Discard SQL result rows without resetting the model schema metadata.
     *
     * @return void
     */
    public static function clearResultRowsForTest(): void {
        self::clearResultsCache();
    }
}
