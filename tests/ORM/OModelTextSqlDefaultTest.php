<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\TestCase;

final class OModelTextSqlDefaultTest extends TestCase {
	/**
	 * Verify mode-independent SQL literals for canonical text types.
	 */
	public function testEscapedTextDefaultsUseConstantExpressions(): void {
		$model = new TextSqlDefaultContractModel();

		$sql = $model->toSQL();

		$expected = [
			"`fixed_text` CHAR(4) COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('415C42') USING utf8mb4))",
			"`variable_text` VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('4F5C27427269656E') USING utf8mb4))",
			"`tiny_text` TINYTEXT COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('6C696E650A09') USING utf8mb4))",
			"`medium_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('433A5C746D705C66696C65') USING utf8mb4))",
			"`long_text` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT (CONVERT(UNHEX('F09F9A8000080D1A7F') USING utf8mb4))"
		];

		foreach ($expected as $definition) {
			self::assertStringContainsString($definition, $sql);
		}
	}

	/**
	 * Verify that SQL generation never changes model default values.
	 */
	public function testOriginalDefaultValuesArePreserved(): void {
		$model = new TextSqlDefaultContractModel();

		$model->toSQL();

		$fields = $model->getModel()['fields'];

		$expected = [
			'fixed_text' => 'A\\B',
			'variable_text' => "O\\'Brien",
			'tiny_text' => "line\n\t",
			'medium_text' => 'C:\\tmp\\file',
			'long_text' => "🚀\0\x08\r\x1a\x7f"
		];

		foreach ($expected as $field => $default) {
			self::assertSame($default, $fields[$field]['default']);
		}
	}

	/**
	 * Verify that ordinary defaults retain readable SQL representations.
	 */
	public function testOrdinarySqlDefaultsRemainReadable(): void {
		$sql = new TextSqlDefaultContractModel()->toSQL();

		$expected = [
			"`readable_text` VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT 'O''Brien 🚀'",
			"`empty_text` TINYTEXT COLLATE utf8mb4_unicode_ci DEFAULT ''",
			"`literal_null_text` MEDIUMTEXT COLLATE utf8mb4_unicode_ci DEFAULT 'NULL'",
			"`legacy_text` VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT 'Legacy'"
		];

		foreach ($expected as $definition) {
			self::assertStringContainsString($definition, $sql);
		}

		self::assertStringNotContainsString(
			'`null_text` LONGTEXT COLLATE utf8mb4_unicode_ci DEFAULT',
			$sql
		);
	}
}

/**
 * Model containing textual defaults requiring different SQL representations.
 */
final class TextSqlDefaultContractModel extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OField(type: OField::CHAR, max: 4, default: 'A\\B')]
	public ?string $fixed_text = null;

	#[OField(type: OField::VARCHAR, max: 16, default: "O\\'Brien")]
	public ?string $variable_text = null;

	#[OField(type: OField::TINYTEXT, default: "line\n\t")]
	public ?string $tiny_text = null;

	#[OField(type: OField::MEDIUMTEXT, default: 'C:\\tmp\\file')]
	public ?string $medium_text = null;

	#[OField(type: OField::LONGTEXT, default: "🚀\0\x08\r\x1a\x7f")]
	public ?string $long_text = null;

	#[OField(type: OField::VARCHAR, max: 16, default: "O'Brien 🚀")]
	public ?string $readable_text = null;

	#[OField(type: OField::TINYTEXT, default: '')]
	public ?string $empty_text = null;

	#[OField(type: OField::MEDIUMTEXT, default: 'NULL')]
	public ?string $literal_null_text = null;

	#[OField(type: OField::LONGTEXT)]
	public ?string $null_text = null;

	#[OField(type: OField::TEXT, max: 16, default: 'Legacy')]
	public ?string $legacy_text = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;
}
