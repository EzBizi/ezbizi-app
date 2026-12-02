<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat text encrypted at rest (Jose 12-02): ChatMessage and ChatReport cast
 * body as encrypted. The column grows to hold a 65,000-character message's
 * ciphertext, and the rows written before are encrypted in place. A row that
 * already decrypts is left alone, so running it twice changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['chat_messages', 'chat_reports'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->mediumText('body')->nullable()->change());

            DB::table($table)->whereNotNull('body')->orderBy('id')->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    try {
                        Crypt::decryptString($row->body);

                        continue;
                    } catch (DecryptException) {
                    }
                    DB::table($table)->where('id', $row->id)->update(['body' => Crypt::encryptString($row->body)]);
                }
            });
        }
    }

    // ponytail: no way back; decrypting every body is a script if it is ever wanted.
    public function down(): void {}
};
