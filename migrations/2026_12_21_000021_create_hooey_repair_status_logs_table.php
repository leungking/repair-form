<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_repair_status_logs', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('repair_id')->unsigned()->nullable();
    $table->integer('discussion_id')->unsigned();
    $table->integer('actor_id')->unsigned();
    $table->string('from_status', 20)->nullable();
    $table->string('to_status', 20);
    $table->timestamps();
    $table->index(['discussion_id', 'id']);
    $table->foreign('repair_id')->references('id')->on('hooey_repairs')->onDelete('set null');
    $table->foreign('discussion_id')->references('id')->on('discussions')->onDelete('cascade');
    $table->foreign('actor_id')->references('id')->on('users')->onDelete('cascade');
});
