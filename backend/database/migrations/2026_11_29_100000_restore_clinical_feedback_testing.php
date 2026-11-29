<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Recreate only the isolated test tables and their two permission grants.
        // The previous cleanup migration remains part of deployed history.
        $testing = require __DIR__.'/2026_11_26_190000_add_clinical_feedback_testing.php';
        $testing->up();
    }

    public function down(): void
    {
        throw new RuntimeException('Remove temporary staff testing through a forward cleanup migration.');
    }
};
