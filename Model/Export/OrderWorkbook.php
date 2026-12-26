<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model\Export;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\File\WriteInterface;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;
use XMLWriter;

class OrderWorkbook
{
    private const NAMESPACE = 'urn:schemas-microsoft-com:office:spreadsheet';
    private const MAX_COLUMNS = 256;
    private const PAGE_ROWS = 65535;
    private const NUMERIC_FIELDS = [
        'base_grand_total', 'grand_total', 'subtotal', 'shipping_and_handling', 'total_refunded',
        'kk_age_hours', 'kk_qty', 'kk_paid', 'kk_balance', 'kk_tax', 'kk_discount', 'kk_weight', 'kk_remaining_qty',
    ];

    /**
     * @param Filesystem $filesystem
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Write a download file for Magento's standard file response.
     *
     * @param array $headers
     * @param string[] $fields
     * @param iterable<array> $rows
     * @return array{type: string, value: string, rm: true}
     */
    public function write(array $headers, array $fields, iterable $rows): array
    {
        $columns = count($fields);
        if ($columns < 1 || $columns > self::MAX_COLUMNS || count($headers) !== $columns) {
            throw new LocalizedException(__('The selected order columns do not fit in an Excel XML workbook.'));
        }

        $directory = $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR);
        $path = 'export/orders-' . bin2hex(random_bytes(16)) . '.xml';
        $file = $directory->openFile($path, 'xb');
        try {
            try {
                $this->writeWorkbook($file, $headers, array_values($fields), $rows);
                $this->requireSuccess($file->flush());
            } catch (Throwable $exception) {
                try {
                    $this->requireSuccess($file->close());
                } catch (Throwable $closeError) {
                    $this->logger->error('Unable to close an incomplete order workbook.', ['exception' => $closeError]);
                }
                throw $exception;
            }
            $this->requireSuccess($file->close());
        } catch (Throwable $exception) {
            try {
                $this->requireSuccess($directory->delete($path));
            } catch (Throwable $cleanupError) {
                $this->logger->error('Unable to remove an incomplete order workbook.', ['exception' => $cleanupError]);
            }
            throw $exception;
        }

        return ['type' => 'filename', 'value' => $path, 'rm' => true];
    }

    /**
     * Drain each XML row to disk and repeat the header in each sheet.
     *
     * @param WriteInterface $file
     * @param array $headers
     * @param string[] $fields
     * @param iterable<array> $rows
     * @return void
     */
    private function writeWorkbook(WriteInterface $file, array $headers, array $fields, iterable $rows): void
    {
        $writer = new XMLWriter();
        $this->requireSuccess(
            $writer->openMemory()
            && $writer->startDocument('1.0', 'UTF-8')
            && $writer->writePi('mso-application', 'progid="Excel.Sheet"')
            && $writer->startElement('Workbook')
            && $writer->writeAttribute('xmlns', self::NAMESPACE)
            && $writer->writeAttribute('xmlns:ss', self::NAMESPACE)
        );

        $sheet = 1;
        $rowCount = 0;
        $this->openSheet($writer, $sheet, $headers);
        $this->flushXml($writer, $file);

        foreach ($rows as $values) {
            if (count($values) !== count($fields)) {
                throw new LocalizedException(__('The order workbook contains a row with unexpected columns.'));
            }
            if ($rowCount === self::PAGE_ROWS) {
                $this->requireSuccess($writer->endElement());
                $this->requireSuccess($writer->endElement());
                $this->openSheet($writer, ++$sheet, $headers);
                $rowCount = 0;
            }
            $this->writeRow($writer, $values, $fields);
            $this->flushXml($writer, $file);
            ++$rowCount;
        }

        $this->requireSuccess($writer->endDocument());
        $this->flushXml($writer, $file);
    }

    /**
     * Start a worksheet and write its header.
     *
     * @param XMLWriter $writer
     * @param int $sheet
     * @param array $headers
     * @return void
     */
    private function openSheet(XMLWriter $writer, int $sheet, array $headers): void
    {
        $this->requireSuccess(
            $writer->startElement('Worksheet')
            && $writer->writeAttribute('ss:Name', 'Orders ' . $sheet)
            && $writer->startElement('Table')
        );
        $this->writeRow($writer, $headers, []);
    }

    /**
     * Type only known measures as numbers, leaving identifiers and translated text as strings.
     *
     * @param XMLWriter $writer
     * @param array $values
     * @param string[] $fields
     * @return void
     */
    private function writeRow(XMLWriter $writer, array $values, array $fields): void
    {
        $this->requireSuccess($writer->startElement('Row'));
        foreach (array_values($values) as $index => $value) {
            $text = $this->cellText($value);
            $numeric = in_array($fields[$index] ?? '', self::NUMERIC_FIELDS, true)
                && is_numeric($text) && trim($text) === $text && is_finite((float) $text);
            // Keep the native XML export's text prefix for formula-like values.
            if (!$numeric && preg_match('/\A[=+\-]/', $text)) {
                $text = ' ' . $text;
            }
            if (mb_strlen($text, 'UTF-8') > 32767) {
                throw new LocalizedException(__('An order cell exceeds the Excel XML cell length limit.'));
            }
            $this->requireSuccess(
                $writer->startElement('Cell')
                && $writer->startElement('Data')
                && $writer->writeAttribute('ss:Type', $numeric ? 'Number' : 'String')
                && $writer->text($text)
            );
            $this->requireSuccess($writer->endElement());
            $this->requireSuccess($writer->endElement());
        }
        $this->requireSuccess($writer->endElement());
    }

    /**
     * Convert native export values to XML-compatible text without interpreting markup.
     *
     * @param mixed $value
     * @return string
     */
    private function cellText(mixed $value): string
    {
        if ($value !== null && !is_scalar($value) && !$value instanceof Stringable) {
            throw new LocalizedException(__('An order cell cannot be written to Excel XML.'));
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', (string) $value);
        if ($text === null) {
            throw new LocalizedException(__('An order cell cannot be written to Excel XML.'));
        }

        return $text;
    }

    /**
     * Reject a short filesystem write so Magento cannot return a truncated workbook.
     *
     * @param XMLWriter $writer
     * @param WriteInterface $file
     * @return void
     */
    private function flushXml(XMLWriter $writer, WriteInterface $file): void
    {
        $chunk = $writer->outputMemory();
        if ($chunk !== '') {
            $this->requireSuccess($file->write($chunk) === strlen($chunk));
        }
    }

    /**
     * Surface XML and filesystem errors as a failed export.
     *
     * @param bool $success
     * @return void
     */
    private function requireSuccess(bool $success): void
    {
        if (!$success) {
            throw new FileSystemException(__('The Excel XML workbook could not be written.'));
        }
    }
}
