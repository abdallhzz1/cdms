<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\{FromArray, WithCustomValueBinder, WithEvents, WithTitle};
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class UserAccountsExport extends DefaultValueBinder implements FromArray, WithCustomValueBinder, WithEvents, WithTitle
{
    public function __construct(private readonly array $rows, private readonly string $filters) {}

    public function title(): string { return __('user_export.sheet'); }

    public function array(): array
    {
        return [[__('user_export.title')], [$this->filters],
            [__('user_export.generated').': '.now()->format('Y-m-d H:i').' | '.__('user_export.total').': '.count($this->rows)], [''],
            array_values(__('user_export.columns')), ...$this->rows];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        // Account data and identifiers are literal text, never executable formulas.
        $cell->setValueExplicit((string) ($value ?? ''), DataType::TYPE_STRING);
        return true;
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event): void {
            $sheet = $event->sheet->getDelegate();
            $last = max(5, 5 + count($this->rows));
            $rtl = app()->getLocale() === 'ar';
            $sheet->setRightToLeft($rtl);
            $sheet->setShowGridlines(false);
            $sheet->getStyle('A1:K'.$last)->getFont()->setName('Arial')->setSize(10);
            $sheet->getStyle('A1:K'.$last)->getAlignment()->setVertical('center')->setHorizontal($rtl ? 'right' : 'left')->setWrapText(true);
            foreach (range(1, 3) as $row) $sheet->mergeCells('A'.$row.':K'.$row);
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $sheet->getRowDimension(1)->setRowHeight(25);
            $sheet->getRowDimension(2)->setRowHeight(32);
            $sheet->getRowDimension(3)->setRowHeight(20);
            $sheet->getRowDimension(4)->setRowHeight(8);
            $sheet->getRowDimension(5)->setRowHeight(28);
            $sheet->getStyle('A5:K5')->getFont()->setBold(true);
            $sheet->getStyle('A5:K5')->getAlignment()->setHorizontal('center');
            $sheet->getStyle('A5:K5')->getBorders()->getBottom()->setBorderStyle('thin')->getColor()->setRGB('888888');
            foreach (['A'=>13, 'B'=>32, 'C'=>34, 'D'=>34, 'E'=>38, 'F'=>34, 'G'=>16, 'H'=>30, 'I'=>28, 'J'=>42, 'K'=>13] as $column=>$width) $sheet->getColumnDimension($column)->setWidth($width);
            foreach ($this->rows as $index=>$values) {
                $lines = max(array_map(fn ($value, $column) => (int) ceil(mb_strlen((string) $value) / max(8, $sheet->getColumnDimension($column)->getWidth() - 3)), $values, range('A', 'K')));
                $sheet->getRowDimension($index + 6)->setRowHeight(max(28, $lines * 16));
            }
            $sheet->getStyle('D6:E'.max(6, $last))->getAlignment()->setHorizontal('left');
            $sheet->setAutoFilter('A5:K'.$last);
            $sheet->freezePane('C6');
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A3)->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 5);
            $sheet->getPageMargins()->setTop(.25)->setBottom(.25)->setLeft(.25)->setRight(.25);
        }];
    }
}
