<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\DTO;

use InvalidArgumentException;
use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;
use Osumi\OsumiFramework\DTO\ODTOMetadataReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MetadataReaderValidDTO extends ODTO {
    public string $ignored = 'default';

    #[ODTOField(required: true)]
    public ?int $id = null;

    #[ODTOField(requiredIf: 'id', header: 'X-Label')]
    public ?string $label = null;

    #[ODTOField(middleware: 'Auth', middlewareProperty: 'user_id')]
    public ?int $userId = null;
}

final class MetadataReaderInheritedDTO extends MetadataReaderBaseDTO {
    #[ODTOField(requiredIf: 'base')]
    public ?bool $child = null;
}

class MetadataReaderBaseDTO extends ODTO {
    #[ODTOField]
    public ?string $base = null;
}

final class MetadataReaderNonNullableDTO extends ODTO {
    #[ODTOField]
    public int $id = 0;
}

final class MetadataReaderUnsupportedDTO extends ODTO {
    #[ODTOField]
    public ?object $value = null;
}

final class MetadataReaderUnknownDependencyDTO extends ODTO {
    #[ODTOField(requiredIf: 'missing')]
    public ?string $value = null;
}

final class MetadataReaderSelfDependencyDTO extends ODTO {
    #[ODTOField(requiredIf: 'value')]
    public ?string $value = null;
}

final class MetadataReaderAmbiguousSourceDTO extends ODTO {
    #[ODTOField(middleware: 'Auth', middlewareProperty: 'id', header: 'X-Id')]
    public ?int $id = null;
}

final class MetadataReaderMissingMiddlewarePropertyDTO extends ODTO {
    #[ODTOField(middleware: 'Auth')]
    public ?int $id = null;
}

final class MetadataReaderInvalidHeaderDTO extends ODTO {
    #[ODTOField(header: '  ')]
    public ?string $token = null;
}

final class MetadataReaderUnconstructedDTO extends ODTO {
    #[ODTOField]
    public ?string $value = null;

    /**
     * Fail deliberately if a metadata reader instantiates the DTO.
     *
     * @return void
     *
     * @throws RuntimeException Always.
     */
    public function __construct() {
        throw new RuntimeException('DTO must not be constructed.');
    }
}

final class ODTOMetadataReaderTest extends TestCase {
    /**
     * Ensure the reader returns only scalar metadata for annotated fields.
     *
     * @return void
     */
    public function testReadsValidatedScalarFieldMetadata(): void {
        self::assertSame([
            [
                'name' => 'id',
                'type' => 'int',
                'required' => true,
                'requiredIf' => null,
                'middleware' => null,
                'middlewareProperty' => null,
                'header' => null
            ],
            [
                'name' => 'label',
                'type' => 'string',
                'required' => false,
                'requiredIf' => 'id',
                'middleware' => null,
                'middlewareProperty' => null,
                'header' => 'X-Label'
            ],
            [
                'name' => 'userId',
                'type' => 'int',
                'required' => false,
                'requiredIf' => null,
                'middleware' => 'Auth',
                'middlewareProperty' => 'user_id',
                'header' => null
            ]
        ], ODTOMetadataReader::read(MetadataReaderValidDTO::class));
    }

    /**
     * Read inherited annotated fields without depending on a DTO instance.
     *
     * @return void
     */
    public function testInheritedFieldsAndMissingInstanceAreSupported(): void {
        $fields = ODTOMetadataReader::read(MetadataReaderInheritedDTO::class);
        self::assertCount(2, $fields);
        $names = array_column($fields, 'name');
        sort($names, SORT_STRING);
        self::assertSame(['base', 'child'], $names);
        foreach ($fields as $field) {
            if ($field['name'] === 'child') {
                self::assertSame('base', $field['requiredIf']);
            }
        }

        self::assertSame(
            'value',
            ODTOMetadataReader::read(MetadataReaderUnconstructedDTO::class)[0]['name']
        );
    }

    /**
     * Reject non-DTO classes before attempting reflection on their fields.
     *
     * @return void
     */
    public function testRejectsNonDtoClasses(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must extend ODTO');
        ODTOMetadataReader::read(self::class);
    }

    /**
     * Reject non-nullable properties as the existing DTO constructor does.
     *
     * @return void
     */
    public function testRejectsNonNullableField(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("DTO property 'id' must be nullable.");
        ODTOMetadataReader::read(MetadataReaderNonNullableDTO::class);
    }

    /**
     * Reject unsupported built-in field types as the constructor does.
     *
     * @return void
     */
    public function testRejectsUnsupportedFieldType(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("DTO property 'value' has unsupported type 'object'.");
        ODTOMetadataReader::read(MetadataReaderUnsupportedDTO::class);
    }

    /**
     * Validate conditional dependencies before loading request values.
     *
     * @return void
     */
    public function testRejectsUnknownRequiredIfDependency(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("references unknown requiredIf field 'missing'");
        ODTOMetadataReader::read(MetadataReaderUnknownDependencyDTO::class);
    }

    /**
     * Reject a field making itself conditionally required.
     *
     * @return void
     */
    public function testRejectsSelfRequiredIfDependency(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot use itself as requiredIf dependency');
        ODTOMetadataReader::read(MetadataReaderSelfDependencyDTO::class);
    }

    /**
     * Prevent conflicting middleware and HTTP-header data sources.
     *
     * @return void
     */
    public function testRejectsAmbiguousSources(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot define both middleware and header sources');
        ODTOMetadataReader::read(MetadataReaderAmbiguousSourceDTO::class);
    }

    /**
     * Require middleware name and context property to be declared together.
     *
     * @return void
     */
    public function testRejectsIncompleteMiddlewareSource(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must define middleware and middlewareProperty together');
        ODTOMetadataReader::read(MetadataReaderMissingMiddlewarePropertyDTO::class);
    }

    /**
     * Reject a blank HTTP header field source.
     *
     * @return void
     */
    public function testRejectsBlankHeaderName(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('contains an empty header name');
        ODTOMetadataReader::read(MetadataReaderInvalidHeaderDTO::class);
    }
}
