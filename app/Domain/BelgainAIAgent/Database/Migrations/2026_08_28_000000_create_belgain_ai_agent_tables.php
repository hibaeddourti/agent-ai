<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        }

        Schema::create('belgian_laws', function (Blueprint $table): void {
            $table->id();
            $table->string('eli_identifier', 10)->unique();
            $table->text('title');
            $table->text('source_url')->unique();
        });

        Schema::create('belgian_law_articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('law_id')->constrained('belgian_laws')->cascadeOnDelete();
            $table->string('article_number', 50);
            $table->longText('content');
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_searchable')->default(true)->index();
            $table->unique(['law_id', 'article_number']);
        });
        $this->addEmbedding('belgian_law_articles');

        Schema::create('belgian_justel_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('eli_identifier', 10)->unique();
            $table->text('source_url')->unique();
            $table->text('title')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('belgian_court_cases', function (Blueprint $table): void {
            $table->id();
            $table->string('ecli', 100)->unique();
            $table->string('court')->nullable()->index();
            $table->date('decision_date')->nullable()->index();
            $table->string('role_number')->nullable();
            $table->string('language', 2)->nullable();
            $table->text('title');
            $table->text('summary')->nullable();
            $table->text('source_url')->unique();
            $table->text('pdf_url')->nullable();
            $table->longText('content');
            $table->timestamps();
        });

        Schema::create('belgian_case_chunks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('case_id')->constrained('belgian_court_cases')->cascadeOnDelete();
            $table->longText('content');
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_searchable')->default(true)->index();
        });
        $this->addEmbedding('belgian_case_chunks');

        Schema::create('belgian_ai_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('session_id')->nullable()->index();
            $table->string('role', 20);
            $table->text('content');
            $table->timestamps();
        });

        Schema::create('belgian_legal_import_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('session_id')->nullable()->index();
            $table->text('message');
            $table->string('language', 2)->default('fr');
            $table->text('search_query');
            $table->text('referenced_law_title')->nullable();
            $table->date('referenced_law_date')->nullable();
            $table->string('referenced_eli_identifier', 10)->nullable();
            $table->string('status', 30)->default('queued')->index();
            $table->text('provisional_answer')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('belgian_jurisprudence_import_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('session_id')->nullable()->index();
            $table->text('message');
            $table->string('language', 2)->default('fr');
            $table->text('search_query');
            $table->string('referenced_ecli', 100)->nullable();
            $table->boolean('ecli_was_explicit')->default(false);
            $table->string('status', 30)->default('queued')->index();
            $table->text('provisional_answer')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('belgian_jurisprudence_import_requests');
        Schema::dropIfExists('belgian_legal_import_requests');
        Schema::dropIfExists('belgian_ai_messages');
        Schema::dropIfExists('belgian_case_chunks');
        Schema::dropIfExists('belgian_court_cases');
        Schema::dropIfExists('belgian_justel_sources');
        Schema::dropIfExists('belgian_law_articles');
        Schema::dropIfExists('belgian_laws');
    }

    private function addEmbedding(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE {$table} ADD COLUMN embedding vector(768) NULL");
            DB::statement("CREATE INDEX {$table}_embedding_hnsw_idx ON {$table} USING hnsw (embedding vector_cosine_ops) WHERE embedding IS NOT NULL");

            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->json('embedding')->nullable();
        });
    }
};
