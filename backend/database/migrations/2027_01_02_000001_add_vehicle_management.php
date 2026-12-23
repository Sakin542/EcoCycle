<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 12: vehicle management. Adds vehicle details and five tables: documents (renewal =
 * new row), maintenance, fuel logs, usage logs and the document reminders already sent.
 * Money is DECIMAL (BDT) and distance is DECIMAL (km), never FLOAT. Logs are voided, never
 * deleted. vehicles.current_latitude / current_longitude are left untouched (Step 13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('brand', 60)->nullable()->after('vehicle_type');
            $table->string('model', 60)->nullable()->after('brand');
            $table->unsignedSmallInteger('manufacture_year')->nullable()->after('model');
            $table->string('colour', 30)->nullable()->after('manufacture_year');
            $table->string('energy_type', 15)->nullable()->after('colour');
            $table->string('chassis_number', 50)->nullable()->unique()->after('registration_number');
            $table->decimal('volume_capacity_m3', 8, 2)->nullable()->after('capacity');
            $table->decimal('odometer_km', 10, 1)->nullable()->after('volume_capacity_m3')->comment('highest valid reading');
            $table->date('purchase_date')->nullable()->after('odometer_km');
            $table->string('photo_path')->nullable()->after('purchase_date');
            $table->text('notes')->nullable()->after('photo_path');
            $table->dateTime('retired_at')->nullable()->after('current_status');
            $table->string('retired_reason', 255)->nullable()->after('retired_at');

            $table->index('energy_type');
            $table->index(['current_status', 'deleted_at']);
        });

        Schema::create('vehicle_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('document_number', 60)->nullable();
            $table->string('issuer', 100)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('expires_on')->nullable()->comment('NULL = never expires');
            $table->decimal('cost', 12, 2)->default(0)->comment('BDT');
            $table->string('file_path')->nullable()->comment('private disk');
            $table->string('file_name', 150)->nullable();
            $table->foreignId('renewed_by_id')->nullable()->constrained('vehicle_documents')->nullOnDelete()->comment('the newer document that replaced this one');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'type', 'archived_at']);
            $table->index(['expires_on', 'archived_at']);
        });

        Schema::create('vehicle_maintenance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->string('type', 15);
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('status', 15)->default('scheduled');
            $table->date('scheduled_for')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->decimal('odometer_km', 10, 1)->nullable();
            $table->string('workshop', 150)->nullable();
            $table->decimal('cost', 12, 2)->nullable()->comment('BDT, set when completed');
            $table->date('next_due_on')->nullable();
            $table->decimal('next_due_km', 10, 1)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehicle_id', 'status']);
            $table->index(['status', 'completed_at']);
        });

        Schema::create('vehicle_fuel_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('filled_at');
            $table->string('energy_type', 15);
            $table->decimal('quantity', 10, 3);
            $table->string('unit', 10);
            $table->decimal('unit_price', 10, 2)->comment('BDT');
            $table->decimal('total_cost', 12, 2)->comment('BDT, quantity x unit_price, set by the server');
            $table->decimal('odometer_km', 10, 1)->nullable();
            $table->boolean('is_full_tank')->default(false);
            $table->string('station', 150)->nullable();
            $table->string('receipt_path')->nullable()->comment('private disk');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'voided_at', 'filled_at']);
            $table->index(['collector_id', 'filled_at']);
        });

        Schema::create('vehicle_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->decimal('start_odometer_km', 10, 1)->nullable();
            $table->decimal('end_odometer_km', 10, 1)->nullable();
            $table->string('purpose', 15);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'voided_at', 'started_at']);
            $table->index(['collector_id', 'ended_at']);
        });

        // One row per reminder sent: (document, recipient, stage) is unique, so running the
        // command twice, or on a day that was already handled, never sends again.
        Schema::create('vehicle_document_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 30);
            $table->boolean('emailed')->default(false);
            $table->dateTime('sent_at');

            $table->unique(['vehicle_document_id', 'user_id', 'stage'], 'vehicle_document_reminders_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_document_reminders');
        Schema::dropIfExists('vehicle_usage_logs');
        Schema::dropIfExists('vehicle_fuel_logs');
        Schema::dropIfExists('vehicle_maintenance_records');
        Schema::dropIfExists('vehicle_documents');

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropIndex(['energy_type']);
            $table->dropIndex(['current_status', 'deleted_at']);
            $table->dropUnique(['chassis_number']);
            $table->dropColumn([
                'brand', 'model', 'manufacture_year', 'colour', 'energy_type', 'chassis_number', 'volume_capacity_m3',
                'odometer_km', 'purchase_date', 'photo_path', 'notes', 'retired_at', 'retired_reason',
            ]);
        });
    }
};
