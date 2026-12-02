<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * relationship_documents.file_hash: SHA-256 of the uploaded file, so staff
 * see when the exact same file was also uploaded by another visitor (or by
 * the same visitor for a different requirement). Set by RelationshipDocument
 * when a row is saved; existing rows are filled in here from their files.
 * A file that can't be read keeps NULL and is simply not compared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relationship_documents', function (Blueprint $table) {
            $table->char('file_hash', 64)->nullable()->after('file_path');
            $table->index('file_hash');
        });

        $disk = Storage::disk('local');
        DB::table('relationship_documents')
            ->whereNull('file_hash')
            ->whereNotNull('file_path')
            ->orderBy('document_id')
            ->select(['document_id', 'file_path'])
            ->chunkById(200, function ($rows) use ($disk) {
                foreach ($rows as $row) {
                    try {
                        if (! $disk->exists($row->file_path)) {
                            continue;
                        }
                        $hash = hash_file('sha256', $disk->path($row->file_path));
                        if ($hash) {
                            DB::table('relationship_documents')->where('document_id', $row->document_id)->update(['file_hash' => $hash]);
                        }
                    } catch (\Throwable) {
                        // Unreadable file: left without a hash.
                    }
                }
            }, 'document_id');
    }

    public function down(): void
    {
        Schema::table('relationship_documents', function (Blueprint $table) {
            $table->dropIndex(['file_hash']);
            $table->dropColumn('file_hash');
        });
    }
};
