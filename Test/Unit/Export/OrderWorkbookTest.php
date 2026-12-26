<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Export;

use KramKit\OrderGrid\Model\Export\OrderWorkbook;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface as Directory;
use Magento\Framework\Filesystem\File\WriteInterface as File;
use Magento\Framework\Phrase;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class OrderWorkbookTest extends TestCase
{
    private const SHEET_NS = 'urn:schemas-microsoft-com:office:spreadsheet';

    public function testWritesTypedCellsWithExactReferencesAndEscapedText(): void
    {
        $xml = '';
        $file = $this->createMock(File::class);
        $file->expects(self::once())->method('flush')->willReturn(true);
        $file->expects(self::once())->method('close')->willReturn(true);
        $file->method('write')->willReturnCallback(static function (string $chunk) use (&$xml): int {
            $xml .= $chunk;
            return strlen($chunk);
        });
        $directory = $this->createMock(Directory::class);
        $directory->expects(self::never())->method('delete');
        $path = '';
        $directory->expects(self::once())->method('openFile')->willReturnCallback(
            static function (string $name, string $mode) use ($file, &$path): File {
                self::assertSame('xb', $mode);
                self::assertMatchesRegularExpression('/\Aexport\/orders-[a-f0-9]{32}\.xml\z/', $name);
                $path = $name;
                return $file;
            }
        );

        $result = $this->workbook($directory)->write(
            [new Phrase('ID'), 'Tracking', 'Total', 'Notes', 'Reference'],
            ['increment_id', 'kk_tracking', 'grand_total', 'customer_name', 'kk_skus'],
            [['12345678901234567890', '0001511122233344455', '-4.2500', "= <配送>&\x00", "'=SAFE"]]
        );

        self::assertSame(['type' => 'filename', 'value' => $path, 'rm' => true], $result);
        self::assertStringContainsString('<?mso-application progid="Excel.Sheet"?>', $xml);
        self::assertStringNotContainsString('ss:Formula', $xml);
        $workbook = simplexml_load_string($xml);
        self::assertNotFalse($workbook);
        $rows = $workbook->children(self::SHEET_NS)->Worksheet->Table->Row;
        self::assertCount(2, $rows);
        self::assertSame('ID', (string) $rows[0]->Cell[0]->Data);
        $cells = [];
        foreach ($rows[1]->Cell as $cell) {
            $cells[] = [(string) $cell->Data->attributes(self::SHEET_NS)->Type, (string) $cell->Data];
        }
        self::assertSame([
            ['String', '12345678901234567890'],
            ['String', '0001511122233344455'],
            ['Number', '-4.2500'],
            ['String', ' = <配送>&'],
            ['String', "'=SAFE"],
        ], $cells);
    }

    public function testClosesAndDeletesTheFileAfterAShortWrite(): void
    {
        $file = $this->createMock(File::class);
        $file->expects(self::once())->method('close')->willReturn(true);
        $file->expects(self::never())->method('flush');
        $file->expects(self::once())->method('write')->willReturn(0);
        $directory = $this->createMock(Directory::class);
        $path = '';
        $directory->method('openFile')->willReturnCallback(static function (string $name) use ($file, &$path): File {
            $path = $name;
            return $file;
        });
        $directory->expects(self::once())->method('delete')->willReturnCallback(
            static function (string $name) use (&$path): bool {
                self::assertSame($path, $name);
                return true;
            }
        );

        $this->expectException(FileSystemException::class);
        $this->workbook($directory)->write(['ID'], ['increment_id'], [['00123']]);
    }

    public function testDiscardsTheWorkbookIfTheRowSourceFailsAfterWritingData(): void
    {
        $file = $this->createMock(File::class);
        $file->expects(self::once())->method('close')->willReturn(true);
        $file->expects(self::never())->method('flush');
        $file->expects(self::exactly(2))->method('write')->willReturnCallback('strlen');
        $directory = $this->createMock(Directory::class);
        $directory->method('openFile')->willReturn($file);
        $directory->expects(self::once())->method('delete')->willReturn(true);
        $rows = static function (): iterable {
            yield ['00123'];
            throw new LocalizedException(new Phrase('Selection changed.'));
        };

        $this->expectExceptionMessage('Selection changed.');
        $this->workbook($directory)->write(['ID'], ['increment_id'], $rows());
    }

    public function testStartsAnotherSheetAfterTheMaximumDataRows(): void
    {
        $headers = 0;
        $sheets = 0;
        $rowsWritten = 0;
        $file = $this->createStub(File::class);
        $file->method('flush')->willReturn(true);
        $file->method('close')->willReturn(true);
        $file->method('write')->willReturnCallback(
            static function (string $chunk) use (&$headers, &$sheets, &$rowsWritten): int {
                $headers += substr_count($chunk, '>Order ID<');
                $sheets += substr_count($chunk, '<Worksheet ');
                $rowsWritten += substr_count($chunk, '<Row>');
                return strlen($chunk);
            }
        );
        $directory = $this->createStub(Directory::class);
        $directory->method('openFile')->willReturn($file);
        $rows = static function (): iterable {
            for ($row = 1; $row <= 65536; $row++) {
                yield [(string) $row];
            }
        };

        $this->workbook($directory)->write(['Order ID'], ['increment_id'], $rows());

        self::assertSame(2, $sheets);
        self::assertSame(2, $headers);
        self::assertSame(65538, $rowsWritten);
    }

    private function workbook(Directory $directory): OrderWorkbook
    {
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);
        return new OrderWorkbook($filesystem, new NullLogger());
    }
}
