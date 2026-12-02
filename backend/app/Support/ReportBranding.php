<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** One identity for generated reports; uploaded originals and import schemas are untouched. */
class ReportBranding
{
    public static function imagePath(): string
    {
        return resource_path('branding/clinical-letterhead.png');
    }

    public static function dataUrl(): string
    {
        return 'data:image/png;base64,'.base64_encode(file_get_contents(self::imagePath()));
    }

    public static function csvHeader($stream): void
    {
        fputcsv($stream, ['جامعة الخليل', 'كلية الطب البشري', 'الدائرة الطبية السريرية']);
        fputcsv($stream, ['Hebron University', 'College of Medicine', 'Clinical Science Department']);
        fputcsv($stream, []);
    }

    /** Called after export-specific layouts, so filters, number formats and data stay intact. */
    public static function spreadsheet(Worksheet $sheet): void
    {
        foreach ($sheet->getDrawingCollection() as $drawing) {
            if ($drawing->getName() === 'Clinical department letterhead') {
                return;
            }
        }
        $lastColumn = $sheet->getHighestColumn();
        $lastRow = $sheet->getHighestRow();
        $repeat = $sheet->getPageSetup()->getRowsToRepeatAtTop();
        $freeze = $sheet->getFreezePane();
        $sheet->insertNewRowBefore(1, 6);
        foreach (range(1, 5) as $row) {
            $sheet->getRowDimension($row)->setRowHeight(22);
        }
        $sheet->getRowDimension(6)->setRowHeight(8);
        $sheet->mergeCells('A1:'.$lastColumn.'5');
        $drawing = new Drawing;
        $drawing->setName('Clinical department letterhead');
        $drawing->setDescription('Hebron University - College of Medicine - Clinical Science Department');
        $drawing->setPath(self::imagePath());
        $drawing->setCoordinates('A1');
        // Fit small sheets too; never stretch the source letterhead.
        $pixels = 0;
        for ($column = 1; $column <= Coordinate::columnIndexFromString($lastColumn); $column++) {
            $width = $sheet->getColumnDimensionByColumn($column)->getWidth();
            $pixels += ($width > 0 ? $width : 10) * 7;
        }
        $drawing->setWidth((int) min(630, max(100, $pixels - 12)));
        $drawing->setOffsetX(4);
        $drawing->setOffsetY(4);
        $drawing->setWorksheet($sheet);
        $sheet->getStyle('A7:'.$lastColumn.($lastRow + 6))->getFont()->setName('Arial')->getColor()->setRGB('000000');
        $sheet->getStyle('A7:'.$lastColumn.($lastRow + 6))->getFill()->setFillType('solid')->getStartColor()->setRGB('FFFFFF');
        $sheet->setShowGridlines(false);
        $sheet->setRightToLeft(app()->getLocale() === 'ar');
        if ($freeze) {
            [$col, $row] = Coordinate::coordinateFromString($freeze);
            $sheet->freezePane($col.((int) $row + 6));
        }
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, max(7, (int) ($repeat[1] ?? 0) + 6));
        $sheet->getPageSetup()->setPrintArea('A1:'.$lastColumn.($lastRow + 6));
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
    }
}
