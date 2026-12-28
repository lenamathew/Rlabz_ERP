<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * History of meeting postponements. Additive only: the meetings table itself is
 * not altered (a postponed meeting keeps status 'scheduled' and simply gets a new
 * scheduled_at); every postponement is recorded here so the original date/time,
 * the reason and who made the change are never lost.
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasTable('meeting_reschedules')) {
            return;
        }

        Schema::create('meeting_reschedules', function (Blueprint $table) {
            // Same character set as `meetings`, so any text in `reason` can be stored.
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('meeting_id')->constrained('meetings')->onDelete('cascade');
            $table->dateTime('old_scheduled_at');
            $table->dateTime('new_scheduled_at');
            $table->text('reason')->nullable();
            $table->foreignId('rescheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('meeting_reschedules');
    }
};
