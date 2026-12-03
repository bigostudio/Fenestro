<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional project name on a lead (2026-11-14): the approved lead WhatsApp messages
 * (COMMUNICATION.docx) use {project_name}. Existing leads keep it empty; a message that
 * needs it asks the admin to add it before the draft is opened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('project_name')->nullable()->after('client_name');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('project_name');
        });
    }
};
