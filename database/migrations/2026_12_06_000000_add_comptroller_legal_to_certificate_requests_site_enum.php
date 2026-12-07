<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const SITES = [
        'comptroller',
        'judicial_police',
        'rnmc',
        'attorney_general',
        'comptroller_legal',
    ];

    /**
     * @var list<string>
     */
    private const PREVIOUS_SITES = [
        'comptroller',
        'judicial_police',
        'rnmc',
        'attorney_general',
    ];

    public function up(): void
    {
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->enum('site', self::SITES)->change();
        });
    }

    public function down(): void
    {
        // Reasignamos las filas del sitio retirado antes de encoger el enum para
        // evitar errores o truncamientos en MySQL con datos existentes.
        DB::table('certificate_requests')
            ->where('site', 'comptroller_legal')
            ->update(['site' => 'comptroller']);

        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->enum('site', self::PREVIOUS_SITES)->change();
        });
    }
};
