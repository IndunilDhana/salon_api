<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('central')->create('catalog_suggestions', function (Blueprint $table) {
            $table->id();
            $table->string('type', 24);
            $table->string('name', 120);
            $table->string('normalized_name', 120);
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamps();
            $table->unique(['type', 'normalized_name']);
        });

        foreach (DB::connection('tenant')->table('catalog_items')->select(['type', 'name'])->cursor() as $item) {
            $this->recordSuggestion($item->type, $item->name);
        }
        foreach (DB::connection('tenant')->table('staff')->select('job_title')->whereNotNull('job_title')->cursor() as $staff) {
            $this->recordSuggestion('job_title', $staff->job_title);
        }
    }

    public function down(): void
    {
        Schema::connection('central')->dropIfExists('catalog_suggestions');
    }

    private function recordSuggestion(string $type, string $name): void
    {
        $name = trim($name);
        if ($name === '') {
            return;
        }
        $now = now();
        $suggestions = DB::connection('central')->table('catalog_suggestions');
        $suggestions->insertOrIgnore([
            'type' => $type,
            'name' => $name,
            'normalized_name' => Str::lower($name),
            'usage_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $suggestions->where('type', $type)->where('normalized_name', Str::lower($name))
            ->increment('usage_count', 1, ['name' => $name, 'updated_at' => $now]);
    }
};
