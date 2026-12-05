<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('community_posts')) {
            Schema::create('community_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->string('category', 30)->default('general'); // general | achievement | lost_found | photo | appreciation | safety
            $table->string('title', 180);
            $table->text('content');
            $table->string('media_path', 255)->nullable();
            $table->unsignedInteger('likes_count')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->string('moderation_status', 20)->default('approved')->index(); // pending | approved | rejected | flagged
            $table->foreignId('moderated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'moderation_status', 'category']);
            });
        }

        if (! Schema::hasTable('community_post_likes')) {
            Schema::create('community_post_likes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('community_post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['community_post_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('community_post_comments')) {
            Schema::create('community_post_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('community_post_id')->constrained('community_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->boolean('is_hidden')->default(false);
            $table->timestamps();

            $table->index(['society_id', 'community_post_id']);
            });
        }

        if (! Schema::hasTable('society_events')) {
            Schema::create('society_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('organizer_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('category', 30)->default('cultural'); // cultural | festival | sports | agm_meeting | wellness | kids | other
            $table->text('description')->nullable();
            $table->string('venue', 180)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('budget_paise')->default(0);
            $table->unsignedBigInteger('actual_expense_paise')->default(0);
            $table->unsignedBigInteger('entry_fee_paise')->default(0);
            $table->unsignedInteger('max_attendees')->nullable();
            $table->unsignedInteger('rsvp_count')->default(0);
            $table->string('status', 20)->default('upcoming')->index(); // upcoming | ongoing | completed | cancelled
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'status', 'starts_at']);
            });
        }

        if (! Schema::hasTable('event_rsvps')) {
            Schema::create('event_rsvps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('society_event_id')->constrained('society_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->unsignedInteger('guests_count')->default(1);
            $table->string('response', 20)->default('going'); // going | maybe | not_going
            $table->timestamps();

            $table->unique(['society_event_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('event_expenses')) {
            Schema::create('event_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('society_event_id')->constrained('society_events')->cascadeOnDelete();
            $table->string('title', 180);
            $table->unsignedBigInteger('amount_paise');
            $table->date('spent_on');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 300)->nullable();
            $table->timestamps();

            $table->index(['society_id', 'society_event_id']);
            });
        }

        if (! Schema::hasTable('marketplace_listings')) {
            Schema::create('marketplace_listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->foreignId('seller_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('flat_id')->nullable()->constrained('flats')->nullOnDelete();
            $table->string('listing_type', 20)->default('sell'); // sell | buy | rent | giveaway | carpool
            $table->string('category', 30)->default('other');
            $table->string('title', 180);
            $table->text('description');
            $table->unsignedBigInteger('price_paise')->default(0);
            $table->boolean('is_negotiable')->default(true);
            $table->string('contact_phone_masked', 30)->nullable();
            $table->string('status', 20)->default('active')->index(); // pending | active | sold | removed
            $table->foreignId('moderated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'status', 'listing_type']);
            });
        }

        if (! Schema::hasTable('local_service_providers')) {
            Schema::create('local_service_providers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('society_id')->constrained('societies')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('category', 30)->default('other');
            $table->string('phone', 20);
            $table->string('description', 400)->nullable();
            $table->unsignedInteger('rating_x10')->default(45);
            $table->unsignedInteger('reviews_count')->default(0);
            $table->boolean('is_verified_by_society')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['society_id', 'category', 'is_active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('local_service_providers');
        Schema::dropIfExists('marketplace_listings');
        Schema::dropIfExists('event_expenses');
        Schema::dropIfExists('event_rsvps');
        Schema::dropIfExists('society_events');
        Schema::dropIfExists('community_post_comments');
        Schema::dropIfExists('community_post_likes');
        Schema::dropIfExists('community_posts');
    }
};
