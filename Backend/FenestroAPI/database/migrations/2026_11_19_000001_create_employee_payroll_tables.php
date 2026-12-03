<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Insights → Employee Records & Payroll (2026-11-19).
 *
 *  - employees: one row per person, soft-deleted when they leave (never erased). Aadhaar and PAN are stored
 *    ENCRYPTED (Laravel encrypted cast, APP_KEY); only their last four characters are kept in clear text for
 *    the masked display ("XXXX XXXX 1234"). employee_code (PV-EID-001 …) is unique and never reused.
 *  - employee_id_counters: the serial behind employee_code (only goes up, so an ID is never reused).
 *  - employee_attendance: one row per employee and date (unique), status full/half present/absent.
 *  - employee_advances: advance payments (soft-deleted when removed; edits and removals are audited).
 *  - employee_employment_periods: earlier employment periods of rehired employees (the current period is on
 *    the employee row), so history is kept when someone rejoins.
 *  - employee_audit_logs: who changed what (salary, attendance, advances, status, personal details).
 *  - action_hub_holidays.description: the company holiday calendar is shared with Action Hub's working
 *    calendar (one list of company holidays); the payroll Holiday Calendar adds a description.
 *
 * Down drops only what this migration added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('employee_code', 30)->unique();
            $t->string('name', 120);
            $t->string('photo_path')->nullable();          // private disk, served only to admins
            $t->text('address')->nullable();
            $t->string('phone', 10)->nullable();
            $t->date('date_of_birth')->nullable();
            $t->text('aadhaar')->nullable();                // encrypted
            $t->string('aadhaar_last4', 4)->nullable();
            $t->text('pan')->nullable();                    // encrypted
            $t->string('pan_last4', 4)->nullable();
            $t->date('date_of_joining');
            $t->date('date_of_exit')->nullable();
            $t->string('role', 80);
            $t->decimal('monthly_salary', 12, 2)->default(0);
            $t->string('blood_group', 4)->nullable();
            $t->string('father_name', 120)->nullable();
            $t->string('family_contact', 10)->nullable();
            $t->string('exit_remarks', 500)->nullable();
            $t->string('rehire_status', 3)->nullable();     // yes | no (deleted employees)
            $t->string('rehire_note', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['deleted_at', 'name']);
        });

        Schema::create('employee_id_counters', function (Blueprint $t) {
            $t->string('prefix', 20)->primary();
            $t->unsignedInteger('last_serial')->default(0);
            $t->timestamps();
        });

        Schema::create('employee_attendance', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete(); // payroll history is never deleted
            $t->date('date');
            $t->string('status', 20); // full_present | half_present | full_absent | half_absent
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['employee_id', 'date']);
        });

        Schema::create('employee_advances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('date');
            $t->decimal('amount', 12, 2);
            $t->string('reason', 500);
            $t->string('payment_mode', 30);
            $t->string('remarks', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['employee_id', 'date']);
        });

        Schema::create('employee_employment_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->date('joined_on');
            $t->date('exited_on');
            $t->string('role', 80)->nullable();
            $t->decimal('monthly_salary', 12, 2)->nullable();
            $t->string('exit_remarks', 500)->nullable();
            $t->string('rehire_note', 1000)->nullable();
            $t->timestamps();
            $t->index(['employee_id', 'joined_on']);
        });

        Schema::create('employee_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $t->string('event', 40);
            $t->json('changes')->nullable();   // sensitive values are never written here (only "changed")
            $t->string('summary', 500)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('user_name', 120)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['employee_id', 'id']);
        });

        Schema::table('action_hub_holidays', function (Blueprint $t) {
            $t->string('description', 500)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('action_hub_holidays', function (Blueprint $t) {
            $t->dropColumn('description');
        });
        Schema::dropIfExists('employee_audit_logs');
        Schema::dropIfExists('employee_employment_periods');
        Schema::dropIfExists('employee_advances');
        Schema::dropIfExists('employee_attendance');
        Schema::dropIfExists('employee_id_counters');
        Schema::dropIfExists('employees');
    }
};
