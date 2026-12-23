<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 11: collector management.
 *
 *  - collectors gain a profile (service area, emergency contact, staff notes) and a record
 *    of who verified or rejected them, when and why.
 *  - collections (runs) gain delivery / failure timestamps, the GPS position of the proof
 *    photo, and the staff check of that proof. STEP 10 already added assigned_by,
 *    assigned_at, en_route_at (the start), completed_at and failure_reason, so those are
 *    not added again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collectors', function (Blueprint $table) {
            $table->string('service_area', 100)->nullable()->after('joining_date');
            $table->string('emergency_contact_name', 100)->nullable()->after('service_area');
            $table->string('emergency_contact_phone', 20)->nullable()->after('emergency_contact_name');
            $table->text('staff_notes')->nullable()->after('emergency_contact_phone');
            $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable()->after('verified_by');
            $table->text('verification_note')->nullable()->after('verified_at');

            $table->index(['verification_status', 'availability_status']);
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->dateTime('delivered_at')->nullable()->after('completed_at');
            $table->dateTime('failed_at')->nullable()->after('delivered_at');
            $table->decimal('proof_latitude', 10, 7)->nullable()->after('proof_image_path');
            $table->decimal('proof_longitude', 10, 7)->nullable()->after('proof_latitude');
            // SHA-256 of the proof photo (the same photo can't prove two pickups) and the
            // automatic checks run on upload: location, photo time, AI recognition.
            $table->char('proof_hash', 64)->nullable()->after('proof_longitude');
            $table->json('proof_checks')->nullable()->after('proof_hash');
            // pending | verified | rejected — NULL until a proof photo is submitted.
            $table->string('verification_status', 15)->nullable()->after('proof_longitude');
            $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable()->after('verified_by');
            $table->text('verification_note')->nullable()->after('verified_at');

            $table->index('verification_status');
            $table->index(['collector_id', 'completed_at']);
            $table->index('proof_hash');
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->dropIndex(['verification_status']);
            $table->dropIndex(['collector_id', 'completed_at']);
            $table->dropIndex(['proof_hash']);
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['delivered_at', 'failed_at', 'proof_latitude', 'proof_longitude', 'proof_hash', 'proof_checks', 'verification_status', 'verified_at', 'verification_note']);
        });

        Schema::table('collectors', function (Blueprint $table) {
            $table->dropIndex(['verification_status', 'availability_status']);
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['service_area', 'emergency_contact_name', 'emergency_contact_phone', 'staff_notes', 'verified_at', 'verification_note']);
        });
    }
};
