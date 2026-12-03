<?php

/**
 * @file plugins/generic/scriptvise/classes/migration/ScriptviseMigration.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseMigration
 *
 * @brief One row per Scriptvise check (or price quote) of one version of one submission file. No manuscript text and no
 *   report is stored here: reports are downloaded from Scriptvise when an editor asks for them.
 */

namespace APP\plugins\generic\scriptvise\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ScriptviseMigration extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scriptvise_checks')) {
            return;
        }
        Schema::create('scriptvise_checks', function (Blueprint $table) {
            $table->bigIncrements('scriptvise_check_row_id');
            $table->bigInteger('context_id');
            $table->bigInteger('submission_id');
            $table->bigInteger('submission_file_id');
            $table->bigInteger('file_id');
            $table->string('file_name', 255)->nullable();
            $table->char('file_sha256', 64);
            $table->string('service', 40);
            // quoted | queued | processing | completed | failed | withdrawn
            $table->string('status', 20);
            $table->string('environment', 20);
            $table->string('quote_id', 64)->nullable();
            $table->string('amount', 16)->nullable();
            $table->string('currency', 3)->nullable();
            $table->integer('word_limit')->nullable();
            $table->integer('quote_words')->nullable();
            $table->dateTime('quote_expires_at')->nullable();
            $table->string('billing_account', 255)->nullable();
            $table->string('external_ref', 64);
            $table->string('idempotency_key', 100)->nullable();
            $table->string('scriptvise_check_id', 64)->nullable();
            $table->integer('words')->nullable();
            $table->string('charge_status', 20)->nullable();
            $table->string('charge_amount', 16)->nullable();
            $table->boolean('report_available')->default(false);
            $table->mediumText('summary')->nullable();
            $table->text('error')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('submitted_by')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->dateTime('completed_at')->nullable();
            $table->index(['submission_file_id', 'file_id'], 'scriptvise_checks_file');
            $table->index(['submission_id'], 'scriptvise_checks_submission');
            $table->index(['scriptvise_check_id'], 'scriptvise_checks_remote');
            $table->unique(['external_ref'], 'scriptvise_checks_external_ref');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scriptvise_checks');
    }
}
