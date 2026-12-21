<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_repairs', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('discussion_id')->unsigned()->unique();
    $table->integer('user_id')->unsigned();
    $table->integer('residence_id')->unsigned()->nullable();
    // plumbing_electric | door_window_lock | elevator | public_facility | wall_floor | other
    $table->string('category', 40)->default('other');
    // low | normal | high | urgent
    $table->string('urgency', 20)->default('normal');
    // Private: author + handler group only, never in the discussion body.
    $table->string('contact', 100)->nullable();
    $table->dateTime('appointment_at')->nullable();
    // pending | processing | done
    $table->string('status', 20)->default('pending');
    $table->integer('assignee_id')->unsigned()->nullable();
    $table->timestamps();
    $table->index(['status', 'id']);
    $table->index(['user_id', 'id']);
    $table->foreign('discussion_id')->references('id')->on('discussions')->onDelete('cascade');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('residence_id')->references('id')->on('hooey_residences')->onDelete('set null');
    $table->foreign('assignee_id')->references('id')->on('users')->onDelete('set null');
});
