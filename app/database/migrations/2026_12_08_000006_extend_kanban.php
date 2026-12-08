<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->text('description')->nullable();
            $table->string('theme', 20)->default('violet');
        });
        Schema::table('cards', function (Blueprint $table): void {
            $table->integer('author_user_id')->nullable();
            $table->foreign('author_user_id')->references('user_id')->on('users')->nullOnDelete();
            $table->integer('assignee_user_id')->nullable();
            $table->foreign('assignee_user_id')->references('user_id')->on('users')->nullOnDelete();
            $table->smallInteger('priority')->default(0);
            $table->date('due_date')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->string('label', 40)->nullable();
        });
        DB::statement('ALTER TABLE cards ALTER COLUMN sort_index TYPE integer');
        DB::statement('ALTER TABLE board_columns ALTER COLUMN ordinal_position TYPE integer');
        Schema::create('board_members', function (Blueprint $table): void {
            $table->integer('board_id');
            $table->foreign('board_id')->references('board_id')->on('boards')->cascadeOnDelete();
            $table->integer('user_id');
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->string('role', 12);
            $table->primary(['board_id', 'user_id']);
            $table->index('user_id');
        });
        Schema::create('board_stars', function (Blueprint $table): void {
            $table->integer('board_id');
            $table->foreign('board_id')->references('board_id')->on('boards')->cascadeOnDelete();
            $table->integer('user_id');
            $table->foreign('user_id')->references('user_id')->on('users')->cascadeOnDelete();
            $table->primary(['board_id', 'user_id']);
        });
        Schema::create('card_checklist_items', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('card_id');
            $table->foreign('card_id')->references('card_id')->on('cards')->cascadeOnDelete();
            $table->string('title', 255);
            $table->boolean('done')->default(false);
            $table->index('card_id');
        });
        Schema::create('card_comments', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('card_id');
            $table->foreign('card_id')->references('card_id')->on('cards')->cascadeOnDelete();
            $table->integer('user_id')->nullable();
            $table->foreign('user_id')->references('user_id')->on('users')->nullOnDelete();
            $table->text('body');
            $table->timestampTz('created_at')->useCurrent();
            $table->index('card_id');
        });
        Schema::create('board_activity', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('board_id');
            $table->foreign('board_id')->references('board_id')->on('boards')->cascadeOnDelete();
            $table->integer('user_id')->nullable();
            $table->foreign('user_id')->references('user_id')->on('users')->nullOnDelete();
            $table->string('action', 30);
            $table->string('subject', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['board_id', 'id']);
        });
        DB::statement("ALTER TABLE board_members ADD CHECK (role IN ('editor','viewer'))");
        DB::statement('ALTER TABLE cards ADD CHECK (priority BETWEEN 0 AND 3)');
    }

    public function down(): void
    {
        foreach (['board_activity', 'card_comments', 'card_checklist_items', 'board_stars', 'board_members'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('cards', function (Blueprint $table): void {
            $table->dropForeign(['author_user_id']);
            $table->dropForeign(['assignee_user_id']);
            $table->dropColumn(['author_user_id', 'assignee_user_id', 'priority', 'due_date', 'is_completed', 'label']);
        });
        Schema::table('boards', fn (Blueprint $table) => $table->dropColumn(['description', 'theme']));
        DB::statement('ALTER TABLE cards ALTER COLUMN sort_index TYPE smallint');
        DB::statement('ALTER TABLE board_columns ALTER COLUMN ordinal_position TYPE smallint');
    }
};
