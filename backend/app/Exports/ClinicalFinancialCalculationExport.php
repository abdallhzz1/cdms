<?php

namespace App\Exports;

use App\Support\ReportBranding;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class ClinicalFinancialCalculationExport implements Export, WithMultipleSheets
{
    public function __construct(
        private readonly string $title,
        private readonly string $scope,
        private readonly string $locale,
        private readonly array $summaryRows,
        private readonly array $detailRows,
    ) {}

    public function sheets(): array
    {
        $ar = $this->locale === 'ar';

        return [
            new ClinicalFinancialCalculationSheet($ar ? 'الملخص' : 'Summary', $this->title, $this->scope, $this->locale,
                $ar ? ['المشرف السريري', 'عدد الأسابيع', 'عدد الأيام', 'الأسابيع حسب الفترة', 'مراكز التدريب']
                    : ['Clinical supervisor', 'Weeks', 'Days', 'Weeks by period', 'Training sites'], $this->summaryRows),
            new ClinicalFinancialCalculationSheet($ar ? 'الأيام والتواريخ' : 'Duty days', $this->title, $this->scope, $this->locale,
                $ar ? ['المشرف السريري', 'الفترة السريرية', 'الأسبوع', 'اليوم', 'التاريخ', 'مركز التدريب', 'المساق']
                    : ['Clinical supervisor', 'Clinical period', 'Week', 'Day', 'Date', 'Training site', 'Course'], $this->detailRows),
        ];
    }
}

class ClinicalFinancialCalculationSheet implements FromArray, WithTitle, WithEvents
{
    public function __construct(
        private readonly string $sheetTitle,
        private readonly string $title,
        private readonly string $scope,
        private readonly string $locale,
        private readonly array $headings,
        private readonly array $rows,
    ) {}

    public function title(): string
    {
        return $this->sheetTitle;
    }

    public function array(): array
    {
        return [[$this->title], [$this->scope], [], $this->headings, ...$this->rows];
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event): void {
            $sheet = $event->sheet->getDelegate();
            ReportBranding::spreadsheet($sheet);
            $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings));
            $lastRow = max(10, 10 + count($this->rows));
            $sheet->setRightToLeft($this->locale === 'ar');
            $sheet->mergeCells("A7:{$lastColumn}7");
            $sheet->mergeCells("A8:{$lastColumn}8");
            $sheet->getStyle("A7:{$lastColumn}8")->getFont()->setBold(true);
            $sheet->getStyle("A7:{$lastColumn}7")->getFont()->setSize(15);
            $sheet->getStyle("A10:{$lastColumn}10")->getFont()->setBold(true);
            $sheet->getStyle("A10:{$lastColumn}10")->getFill()->setFillType('solid')->getStartColor()->setRGB('EEEEEE');
            $sheet->getStyle("A10:{$lastColumn}{$lastRow}")->getAlignment()->setWrapText(true)->setVertical('center');
            $sheet->getStyle("A10:{$lastColumn}{$lastRow}")->getBorders()->getBottom()->setBorderStyle('hair')->getColor()->setRGB('BBBBBB');
            foreach (range(1, count($this->headings)) as $index) {
                $sheet->getColumnDimensionByColumn($index)->setWidth(in_array($index, [2, 3, 4, 5], true) ? 23 : 34);
            }
            $sheet->getRowDimension(10)->setRowHeight(30);
            $sheet->freezePane('A11');
            if ($this->rows) $sheet->setAutoFilter("A10:{$lastColumn}{$lastRow}");
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 10);
        }];
    }
}
