<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->foreignId('raised_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('ticket_number', 50);
            $table->string('category', 40); // plumbing | electrical | housekeeping | lift | parking | security | billing | other
            $table->string('priority', 20)->default('medium')->index(); // low | medium | high | urgent
            $table->string('scope', 20)->default('flat'); // flat | common_area
            $table->string('title', 180);
            $table->text('description');
            $table->string('attachment_path', 255)->nullable();
            $table->string('status', 25)->default('open')->index(); // open | assigned | in_progress | escalated | resolved | closed | reopened
            $table->timestamp('sla_due_at');
            $table->unsignedTinyInteger('escalation_level')->default(0);
            $table->timestamp('escalated_at')->nullable();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('resolution_notes', 1000)->nullable();
            $table->unsignedTinyInteger('resident_rating')->nullable();
            $table->timestamps();

            $table->unique(['society_id', 'ticket_number']);
            $table->index(['society_id', 'status']);
            $table->index(['society_id', 'assigned_to_user_id', 'status']);
        });

        Schema::create('complaint_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('complaint_id')->constrained('complaints')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->boolean('is_internal')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['society_id', 'complaint_id']);
        });

        Schema::create('notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('published_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('content');
            $table->string('category', 30)->default('general'); // general | maintenance | emergency | event | meeting | financial
            $table->string('priority', 20)->default('info'); // info | warning | critical
            $table->string('target_scope', 20)->default('all'); // all | building | flat
            $table->foreignId('target_building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->foreignId('target_flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_published')->default(true)->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['society_id', 'is_published', 'target_scope']);
        });

        Schema::create('notice_acknowledgements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('notice_id')->constrained('notices')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('acknowledged_at');

            $table->unique(['notice_id', 'user_id']);
        });

        Schema::create('polls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('question', 250);
            $table->string('description', 500)->nullable();
            $table->boolean('allow_multiple')->default(false);
            $table->boolean('is_anonymous')->default(false);
            $table->string('eligible_voters', 25)->default('all_residents'); // all_residents | owners_only
            $table->timestamp('closes_at')->nullable();
            $table->string('status', 20)->default('active')->index(); // active | closed
            $table->timestamps();
        });

        Schema::create('poll_options', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('poll_id')->constrained('polls')->cascadeOnDelete();
            $table->string('option_text', 180);
            $table->unsignedInteger('votes_count')->default(0);
            $table->timestamps();
        });

        Schema::create('poll_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('poll_id')->constrained('polls')->cascadeOnDelete();
            $table->foreignId('poll_option_id')->constrained('poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['poll_id', 'poll_option_id', 'user_id']);
        });

        Schema::create('discussion_threads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('channel', 30)->default('general'); // general | committee | maintenance | events
            $table->text('body');
            $table->boolean('is_locked')->default(false);
            $table->unsignedInteger('posts_count')->default(0);
            $table->timestamps();
        });

        Schema::create('discussion_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('thread_id')->constrained('discussion_threads')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['society_id', 'thread_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discussion_posts');
        Schema::dropIfExists('discussion_threads');
        Schema::dropIfExists('poll_votes');
        Schema::dropIfExists('poll_options');
        Schema::dropIfExists('polls');
        Schema::dropIfExists('notice_acknowledgements');
        Schema::dropIfExists('notices');
        Schema::dropIfExists('complaint_comments');
        Schema::dropIfExists('complaints');
    }
};
