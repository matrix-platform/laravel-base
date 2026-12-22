<?php //>

namespace MatrixPlatform\Support;

use LogicException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class ExportWriter {

    private const SHEET = 'Data';

    public const SHEET_ROWS = 1048575;

    /**
     * @var list<string>
     */
    private array $titles = [];

    private ?Writer $writer = null;

    private int $written = 0;

    public function __construct(private string $path, private int $sheetRows = self::SHEET_ROWS) {}

    /**
     * @param list<string> $values
     */
    public function add(array $values): void {
        $writer = $this->writer();

        if ($this->written > 0 && $this->written % $this->sheetRows === 0) {
            $sheet = $writer->addNewSheetAndMakeItCurrent();

            $sheet->setName(self::SHEET . ' ' . intdiv($this->written, $this->sheetRows) + 1);
            $writer->addRow(Row::fromValues($this->titles, detectFormulas: false));
        }

        $writer->addRow(Row::fromValues($values, detectFormulas: false));

        $this->written++;
    }

    public function close(): void {
        $this->writer()->close();
    }

    /**
     * @param list<string> $titles
     */
    public function open(array $titles): void {
        $this->titles = $titles;
        $this->writer = new Writer();

        $this->writer->openToFile($this->path);
        $this->writer->getCurrentSheet()->setName(self::SHEET);
        $this->writer->addRow(Row::fromValues($titles, detectFormulas: false));
    }

    private function writer(): Writer {
        if ($this->writer === null) {
            throw new LogicException('The export writer is not open');
        }

        return $this->writer;
    }

}
