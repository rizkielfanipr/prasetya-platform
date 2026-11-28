<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0018: pillars become themes, and the target share goes away.
 *
 * The word never carried its meaning, the number could not be changed from any screen, and the calendar drew a
 * target marker against a plan nobody enforced. Themes are labels, so the column is dropped rather than hidden.
 *
 * A fresh migrate and a database that has been running do not agree on this schema: `content_items.content_pillar_id`
 * carries a foreign key in one and not the other, while both keep an index of the same name. Every step below
 * therefore asks what exists before it changes anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropForeignKeyIfPresent('content_items', 'content_pillar_id');

        Schema::rename('content_pillars', 'content_themes');

        Schema::table('content_themes', function (Blueprint $table): void {
            $table->dropColumn('target_share');
        });

        Schema::table('content_items', function (Blueprint $table): void {
            $table->renameColumn('content_pillar_id', 'content_theme_id');
        });

        Schema::table('content_items', function (Blueprint $table): void {
            $table->foreign('content_theme_id')->references('id')->on('content_themes');
        });
    }

    /**
     * The target share returns as an empty column: the shares of 40, 25, 20 and 15 are not recoverable from the
     * database. They live in resources/content-brands/prasetya-webworks.json if they are ever wanted again.
     */
    public function down(): void
    {
        $this->dropForeignKeyIfPresent('content_items', 'content_theme_id');

        Schema::table('content_items', function (Blueprint $table): void {
            $table->renameColumn('content_theme_id', 'content_pillar_id');
        });

        Schema::table('content_themes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('target_share')->default(0)->after('description');
        });

        Schema::rename('content_themes', 'content_pillars');
    }

    /**
     * Drop the foreign key on a column only when one is actually there. The index the column keeps is left alone:
     * MySQL reuses or drops it depending on the key length, and the rename needs it in place either way.
     */
    private function dropForeignKeyIfPresent(string $table, string $column): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] !== [$column]) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropForeign([$column]);
            });

            return;
        }
    }
};
