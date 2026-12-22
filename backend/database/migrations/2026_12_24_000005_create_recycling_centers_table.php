<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recycling_centers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('registration_number', 60)->unique();
            $table->foreignId('address_id')->nullable()->constrained()->nullOnDelete();
            // The Recycling Center Manager account responsible for this centre.
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('contact_person', 120);
            $table->string('phone', 30);
            $table->string('email')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('processing_capacity', 12, 2)->default(0)->comment('kg per day');
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['latitude', 'longitude']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recycling_centers');
    }
};
