<?php

/**
 * webtrees AI chat
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace Tomasuz\WebtreesAiChat;

use Fisharebest\Webtrees\DB;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;

use function date;
use function strtr;
use function time;

/**
 * Stores questions and answers in the table "<prefix>ai_chat_log".
 */
final class ChatLog
{
    public const string TABLE = 'ai_chat_log';

    public const int SCHEMA_VERSION = 1;

    /**
     * Create or update the table.  Returns the new schema version.
     */
    public function updateSchema(int $current_version): int
    {
        if ($current_version < 1 && !DB::schema()->hasTable(self::TABLE)) {
            DB::schema()->create(self::TABLE, static function (Blueprint $table): void {
                $table->bigIncrements('log_id');
                $table->timestamp('created_at')->index();
                $table->integer('gedcom_id');
                $table->integer('user_id')->nullable();
                $table->string('user_name', 32)->default('');
                $table->string('ip_address', 45)->default('');
                $table->string('conversation_id', 36)->default('');
                $table->string('focus_xref', 20)->default('');
                $table->text('question');
                $table->mediumText('answer')->nullable();
                $table->text('error')->nullable();
                $table->mediumText('tool_calls')->nullable();
                $table->string('model', 255)->default('');
                $table->integer('duration_ms')->default(0);
                $table->integer('prompt_tokens')->default(0);
                $table->integer('completion_tokens')->default(0);

                $table->index(['gedcom_id', 'created_at']);
                $table->index('user_id');
                $table->index('conversation_id');

                // Deleting a tree deletes its log.  Deleting a user keeps the
                // log, with the user name that was saved at the time.
                $table->foreign('gedcom_id')->references('gedcom_id')->on('gedcom')->onDelete('cascade');
                $table->foreign('user_id')->references('user_id')->on('user')->onDelete('set null');
            });
        }

        return self::SCHEMA_VERSION;
    }

    /**
     * @param array<string,int|string|null> $row
     */
    public function add(array $row): void
    {
        $row['created_at'] = date('Y-m-d H:i:s');

        DB::table(self::TABLE)->insert($row);
    }

    public function purgeOlderThan(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        return DB::table(self::TABLE)
            ->where('created_at', '<', date('Y-m-d H:i:s', time() - $days * 86400))
            ->delete();
    }

    public function delete(int $log_id): int
    {
        return DB::table(self::TABLE)->where('log_id', '=', $log_id)->delete();
    }

    /**
     * Delete the entries that match the filters (all entries when there are no filters).
     *
     * @param array{tree:int,user:string,search:string,conversation:string} $filters
     */
    public function deleteMatching(array $filters): int
    {
        return $this->filtered($filters)->delete();
    }

    /**
     * @param array{tree:int,user:string,search:string,conversation:string} $filters
     *
     * @return array{0:list<object>,1:int}
     */
    public function search(array $filters, int $offset, int $limit): array
    {
        $total = $this->filtered($filters)->count();
        $rows  = $this->filtered($filters)
            ->orderByDesc('created_at')
            ->orderByDesc('log_id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->all();

        return [$rows, $total];
    }

    /**
     * @param array{tree:int,user:string,search:string,conversation:string} $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = DB::table(self::TABLE);

        if ($filters['tree'] > 0) {
            $query->where('gedcom_id', '=', $filters['tree']);
        }

        if ($filters['user'] !== '') {
            $query->where('user_name', DB::iLike(), $this->like($filters['user']));
        }

        if ($filters['conversation'] !== '') {
            $query->where('conversation_id', '=', $filters['conversation']);
        }

        if ($filters['search'] !== '') {
            $like = $this->like($filters['search']);

            $query->where(static function (Builder $query) use ($like): void {
                $query
                    ->where('question', DB::iLike(), $like)
                    ->orWhere('answer', DB::iLike(), $like);
            });
        }

        return $query;
    }

    private function like(string $text): string
    {
        return '%' . strtr($text, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
    }
}
