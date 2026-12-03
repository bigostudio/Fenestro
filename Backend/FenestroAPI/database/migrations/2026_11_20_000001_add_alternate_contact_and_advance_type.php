<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee Records & Payroll (2026-11-20):
 *  - employees.alternate_contact: an Alternate Contact Number (optional, 10-digit mobile).
 *  - employee_advances.type: the advance ledger has two kinds of entry — 'paid' (Advance Paid: money given to the
 *    employee) and 'repaid' (Advance Paid Back). Every existing entry was an advance given, so it becomes 'paid'.
 *    Outstanding balance = Advance Paid − Advance Paid Back. Advances never touch salary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $t) {
            $t->string('alternate_contact', 15)->nullable()->after('family_contact');
        });
        Schema::table('employee_advances', function (Blueprint $t) {
            $t->string('type', 10)->default('paid')->after('date');
        });
    }

    public function down(): void
    {
        Schema::table('employee_advances', fn (Blueprint $t) => $t->dropColumn('type'));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('alternate_contact'));
    }
};
