<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('paymos_bagisto_settings')) {
            Schema::create('paymos_bagisto_settings', static function (Blueprint $table): void {
                $table->string('setting_key', 128)->primary();
                $table->longText('setting_value');
                $table->unsignedBigInteger('updated_at');
            });
        }

        if (!Schema::hasTable('paymos_bagisto_webhook_events')) {
            Schema::create('paymos_bagisto_webhook_events', static function (Blueprint $table): void {
                $table->string('event_id', 128)->primary();
                $table->string('owner_token', 64);
                $table->string('state', 16);
                $table->unsignedBigInteger('expires_at')->index('idx_paymos_bagisto_events_exp');
                $table->unsignedBigInteger('created_at');
            });
        }

        if (!Schema::hasTable('paymos_bagisto_invoice_snapshots')) {
            Schema::create('paymos_bagisto_invoice_snapshots', static function (Blueprint $table): void {
                $table->string('external_order_id', 128)->primary();
                $table->string('paymos_invoice_id', 128)->index('idx_paymos_bagisto_snap_inv');
                $table->string('platform_ref', 128)->index('idx_paymos_bagisto_snap_ref');
                $table->string('client_id', 64)->nullable();
                $table->text('payload_meta')->nullable();
                $table->string('amount', 64);
                $table->string('invoice_total', 64)->nullable();
                $table->string('currency', 16);
                $table->string('environment', 16);
                $table->string('project_id', 64);
                $table->text('payment_url');
                $table->string('transaction_id', 128)->nullable()->index('idx_paymos_bagisto_snap_tx');
                $table->unsignedBigInteger('expires_at')->nullable();
                $table->unsignedInteger('renewal_attempt')->default(0);
                $table->string('status', 32)->default('creating');
                $table->string('paid_late_noted', 128)->nullable();
                $table->unsignedBigInteger('created_at')->index('idx_paymos_bagisto_snap_created');
                $table->unsignedBigInteger('updated_at');
            });
        }

        if (!Schema::hasTable('paymos_bagisto_refund_intents')) {
            Schema::create('paymos_bagisto_refund_intents', static function (Blueprint $table): void {
                $table->string('operation_id', 36)->primary();
                $table->string('installation_id', 36);
                $table->string('request_token', 64);
                $table->string('external_order_id', 200)->unique('uq_paymos_bagisto_ref_ext');
                $table->string('native_payment_key', 64)->index('idx_paymos_bagisto_ref_key');
                $table->string('withdrawal_id', 128)->nullable()->unique('uq_paymos_bagisto_ref_wdr');
                $table->longText('payload');
                $table->unsignedBigInteger('version');
                $table->unsignedBigInteger('created_at');
                $table->unsignedBigInteger('next_check');
                $table->unique(['installation_id', 'request_token'], 'uq_paymos_bagisto_ref_tok');
                $table->index(['next_check', 'operation_id'], 'idx_paymos_bagisto_ref_due');
            });
        }

        if (!Schema::hasTable('paymos_bagisto_refund_observations')) {
            Schema::create('paymos_bagisto_refund_observations', static function (Blueprint $table): void {
                $table->string('withdrawal_id', 128)->primary();
                $table->string('native_payment_key', 64)->index('idx_paymos_bagisto_ext_key');
                $table->longText('payload');
                $table->unsignedBigInteger('updated_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('paymos_bagisto_refund_observations');
        Schema::dropIfExists('paymos_bagisto_refund_intents');
        Schema::dropIfExists('paymos_bagisto_invoice_snapshots');
        Schema::dropIfExists('paymos_bagisto_webhook_events');
        Schema::dropIfExists('paymos_bagisto_settings');
    }
};
