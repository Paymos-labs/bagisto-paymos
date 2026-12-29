<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('paymos_bagisto_invoices', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('external_order_id', 128)->unique();
            $table->string('invoice_id', 128)->unique();
            $table->string('project_id', 128)->index();
            $table->boolean('is_test')->default(false);
            $table->string('amount', 64);
            $table->string('currency', 16);
            $table->string('status', 32)->default('awaiting_client')->index();
            $table->string('payment_url', 2048)->nullable();
            $table->boolean('manual_review')->default(false);
            $table->json('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('paymos_bagisto_webhook_events', static function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 128)->unique();
            $table->string('event_type', 128)->nullable();
            $table->string('status', 32)->default('in_progress')->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paymos_bagisto_webhook_events');
        Schema::dropIfExists('paymos_bagisto_invoices');
    }
};
