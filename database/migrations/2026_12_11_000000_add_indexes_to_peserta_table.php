<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddIndexesToPesertaTable extends Migration
{
    /**
     * Index untuk halaman /admin/peserta (filter event/komwil/unit + range no_peserta).
     * Sebelumnya tabel peserta hanya punya PRIMARY KEY, semua filter = full table scan.
     *
     * @return void
     */
    public function up()
    {
        $existing = $this->existingIndexes();

        $indexes = [
            'peserta_event_id_deleted_at_index' => ['event_id', 'deleted_at'],
            'peserta_komwil_id_deleted_at_index' => ['komwil_id', 'deleted_at'],
            'peserta_unit_id_deleted_at_index' => ['unit_id', 'deleted_at'],
            'peserta_no_peserta_index' => ['no_peserta'],
        ];

        foreach ($indexes as $name => $columns) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            Schema::table('peserta', function (Blueprint $table) use ($columns, $name) {
                $table->index($columns, $name);
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        $existing = $this->existingIndexes();

        foreach ([
            'peserta_event_id_deleted_at_index',
            'peserta_komwil_id_deleted_at_index',
            'peserta_unit_id_deleted_at_index',
            'peserta_no_peserta_index',
        ] as $name) {
            if (!in_array($name, $existing, true)) {
                continue;
            }
            Schema::table('peserta', function (Blueprint $table) use ($name) {
                $table->dropIndex($name);
            });
        }
    }

    private function existingIndexes()
    {
        return array_map(function ($row) {
            return $row->Key_name;
        }, DB::select('SHOW INDEX FROM peserta'));
    }
}