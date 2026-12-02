<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A customer's request to move from the agency they belong to to another,
     * and the old agency's decision on it (ROADMAP → Customer transfers).
     *
     * The old agency decides, because the customer may still owe it money or
     * travel: it releases (`users.tenant_id` moves, every token is revoked) or
     * declines with a reason. A closed agency has nobody to decide, so the
     * super admin may release on its behalf.
     *
     * Central, because both agencies and the platform read it.
     */
    public function up(): void
    {
        Schema::create('customer_transfers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Set to user_id while the request is pending and NULL once it is
            // decided or cancelled, so the unique key allows one pending
            // request per customer and any number of closed ones - the same
            // slot plan change requests use (pending_for_tenant_id).
            $table->unsignedBigInteger('pending_for_user_id')->nullable()->unique();

            $table->string('from_tenant_id')->index();
            $table->string('to_tenant_id')->index();

            $table->unsignedTinyInteger('status')->default(1)->index();
            $table->timestamp('requested_at');

            // Bare actor column with no foreign key, like every other actor
            // column: the request must outlive the people who decided it.
            $table->foreignId('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decline_reason')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // RESTRICT, like plan change requests: a transfer is part of both
            // agencies' record and must not vanish with a tenant row.
            $table->foreign('from_tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreign('to_tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_transfers');
    }
};
