<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('email');
            $table->string('first')->default('')->first();
            $table->dropColumn(['mac', 'ref']);
            $table->renameColumn('html', 'page');
            $table->dropIndex('customers_state');
            $table->index(['country', 'status'], 'customers_by_country');
            $table->renameIndex('customers_by_country', 'customers_place');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->string('name', 80)->nullable()->change();
            $table->unsignedBigInteger('points')->default(5)->change();
        });

        // Only when it isn't there, asked in the usual ways.
        if (! Schema::hasColumn('customers', 'phone')) Schema::table('customers', fn (Blueprint $table) => $table->string('wrong'));
        if (Schema::hasColumns('customers', ['phone', 'page']) && Schema::hasTable('orders') && ! Schema::hasTable('nope')) {
            Schema::table('orders', fn (Blueprint $table) => $table->string('checked')->nullable());
        }

        // An index of its own replaces the one MySQL added for the key, and dropping the key leaves the index.
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['parent_id', 'code']);
            $table->foreign('courier_id')->references('id')->on('customers')->restrictOnDelete();
        });
        Schema::table('orders', fn (Blueprint $table) => $table->dropForeign(['courier_id']));

        Schema::create('old_name', fn (Blueprint $table) => $table->id());
        Schema::create('points_at_it', fn (Blueprint $table) => $table->foreignId('old_id')->constrained('old_name'));
        Schema::rename('old_name', 'new_name');
        Schema::create('gone', fn (Blueprint $table) => $table->id());
        Schema::dropIfExists('gone');
        Schema::dropIfExists('never_was');

        foreach (DB::table('customers')->get() as $row) DB::table('customers')->where('id', $row->id)->update(['name' => 'x']);
    }
};
