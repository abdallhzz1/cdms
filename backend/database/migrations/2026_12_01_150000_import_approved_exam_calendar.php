<?php

use App\Services\ApprovedExamCalendarImporter;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Production's 2026/2027 year is ensured by the existing bootstrap
        // migration. Tests create their own year and exercise the importer.
        if (! app()->environment('testing')) {
            app(ApprovedExamCalendarImporter::class)->import();
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Approved calendar records and their edit history must be retained.');
    }
};
