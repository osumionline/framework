<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\ORM\OJsonType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class OJsonTypeTest extends TestCase {
    /**
     * @return array<string, array{string}>
     */
    public static function validDocumentProvider(): array {
        return [
            'empty object' => ['{}'],
            'empty array' => ['[]'],
            'empty string' => ['""'],
            'JSON null' => ['null'],
            'boolean true' => ['true'],
            'boolean false' => ['false'],
            'integer' => ['123'],
            'negative integer' => ['-123'],
            'decimal' => ['12.3400'],
            'exponent' => ['1.25e+10'],
            'numeric string' => ['"123"'],
            'null string' => ['"null"'],
            'Unicode string' => ['"é雪🚀"'],
            'Unicode escapes' => ['"\u00e9\u96ea"'],
            'surrogate pair' => ['"\uD83D\uDE80"'],
            'escaped control characters' => ['"line\n\t\u0000"'],
            'escaped quotes' => ['{"value":"\"quoted\""}'],
            'escaped backslash' => ['{"value":"C:\\\\tmp"}'],
            'nested document' => [
                '{"items":[1,true,null,{"name":"Earth"}]}'
            ],
            'unsigned BIGINT' => ['18446744073709551615'],
            'high precision decimal' => [
                '12345678901234567890.123456789'
            ],
            'exact numeric document' => [
                '{"id":18446744073709551615,"amount":123.4567890123456789}'
            ],
            'leading and trailing whitespace' => [
                " \n\t{\"value\": 1}\r\n "
            ],
            'duplicate object keys' => [
                '{"value":1,"value":2}'
            ]
        ];
    }

    #[DataProvider('validDocumentProvider')]
    public function testValidDocumentsArePreserved(
        string $document
    ): void {
        self::assertSame(
            $document,
            OJsonType::normalizeValue('payload', $document)
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDocumentProvider(): array {
        return [
            'empty document' => [''],
            'whitespace only' => [" \n\t"],
            'plain text' => ['hello'],
            'incomplete object' => ['{"value":'],
            'incomplete array' => ['[1,2'],
            'missing quotes' => ['{value:1}'],
            'trailing object comma' => ['{"value":1,}'],
            'trailing array comma' => ['[1,2,]'],
            'multiple documents' => ['{} []'],
            'leading number zero' => ['0123'],
            'invalid number' => ['1.'],
            'invalid literal' => ['undefined'],
            'uppercase null' => ['NULL'],
            'NaN literal' => ['NaN'],
            'infinity literal' => ['Infinity'],
            'invalid escape' => ['"\q"'],
            'isolated high surrogate' => ['"\uD800"'],
            'isolated low surrogate' => ['"\uDC00"'],
            'unescaped control character' => [
                "\"line\nbreak\""
            ],
            'invalid UTF-8' => [
                "\"\xC3\x28\""
            ],
            'incomplete UTF-8' => [
                "\"\xF0\x9F\""
            ]
        ];
    }

    #[DataProvider('invalidDocumentProvider')]
    public function testInvalidDocumentsAreRejected(
        string $document
    ): void {
        $this->expectException(UnexpectedValueException::class);

        $this->expectExceptionMessage(
            "The 'payload' field must contain valid JSON."
        );

        OJsonType::normalizeValue('payload', $document);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStringValueProvider(): array {
        return [
            'PHP null' => [null],
            'integer' => [123],
            'float' => [12.5],
            'boolean true' => [true],
            'boolean false' => [false],
            'empty array' => [[]],
            'list' => [[1, 2, 3]],
            'associative array' => [['value' => 1]],
            'object' => [(object) ['value' => 1]]
        ];
    }

    #[DataProvider('nonStringValueProvider')]
    public function testNonStringValuesAreRejected(
        mixed $value
    ): void {
        $this->expectException(UnexpectedValueException::class);

        $this->expectExceptionMessage(
            "Value for field 'payload' must be an encoded JSON string."
        );

        OJsonType::normalizeValue('payload', $value);
    }

    public function testDepthLimitIsEnforced(): void {
        $depth = OJsonType::MAX_DEPTH + 1;

        $document =
            str_repeat('[', $depth) .
            '0' .
            str_repeat(']', $depth);

        $this->expectException(UnexpectedValueException::class);

        $this->expectExceptionMessage(
            "The 'payload' field must contain valid JSON."
        );

        OJsonType::normalizeValue('payload', $document);
    }

    public function testLargeDocumentIsPreserved(): void {
        $document =
            '{"value":"' .
            str_repeat('é', 32768) .
            '🚀"}';

        self::assertGreaterThan(
            65535,
            strlen($document)
        );

        self::assertSame(
            $document,
            OJsonType::normalizeValue('payload', $document)
        );
    }
}
