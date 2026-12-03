<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Call masking (Eve, EzAI 01a23ca9, 12-03): technicians reach a customer
 * through one masking line plus the job's 3-digit extension, so the
 * customer's number is never shown to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_connections', function (Blueprint $table) {
            $table->uuid('masking_number_id')->nullable();
            $table->json('masking_user_ids')->nullable();
            $table->boolean('masking_leads')->default(false);
            // Twilio holds the recording; EzBizi streams it, never copies it.
            $table->boolean('masking_record')->default(false);
            // What number the client sees: the branch line, or by service area.
            $table->string('masking_client_sees', 16)->default('branch');
            // Spoken before a recorded masked call; null = the built-in sentence.
            $table->string('masking_disclaimer', 300)->nullable();
        });
        Schema::table('jobs', function (Blueprint $table) {
            $table->string('mask_extension', 3)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('jobs', fn (Blueprint $table) => $table->dropColumn('mask_extension'));
        Schema::table('phone_connections', fn (Blueprint $table) => $table->dropColumn(['masking_number_id', 'masking_user_ids', 'masking_leads', 'masking_record', 'masking_client_sees', 'masking_disclaimer']));
    }
};
