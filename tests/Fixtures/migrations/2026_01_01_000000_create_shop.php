<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('email', 120)->nullable()->index();
            $table->char('country', 2)->default('SA');
            $table->enum('status', ['New', 'active', 'on hold'])->default('New');
            $table->set('tags', ['a', 'b'])->nullable();
            $table->boolean('is_vip')->default(false);
            $table->decimal('balance', 12, 3)->default(0);
            $table->decimal('credit', 8, 2)->unsigned()->default(10.50);
            $table->float('ratio')->nullable();
            $table->double('score')->default(1.5);
            $table->tinyInteger('level')->default(-1);
            $table->unsignedSmallInteger('visits')->default(0);
            $table->mediumInteger('points')->nullable();
            $table->year('since')->nullable();
            $table->date('born_on')->nullable();
            $table->time('call_at')->nullable();
            $table->dateTime('seen_at', 3)->nullable();
            $table->timestamp('verified_at')->useCurrent();
            $table->timestamp('synced_at')->useCurrent()->useCurrentOnUpdate();
            $table->json('settings')->nullable();
            $table->text('notes')->nullable()->comment("the customer's notes, (all) of them");
            $table->longText('html')->nullable();
            $table->binary('photo')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->macAddress('mac')->nullable();
            $table->ulid('ref')->nullable();
            $table->rememberToken();
            $table->nullableMorphs('owner');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'country'], 'customers_state');
            $table->fullText('notes');
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->unsignedBigInteger('courier_id')->index();
            $table->string('code', 40);
            $table->integer('total')->storedAs('1 + 1');
            $table->unique(['customer_id', 'code']);
        });

        Schema::create('order_tag', function (Blueprint $table) {
            $table->foreignId('order_id')->constrained()->cascadeOnDelete()->cascadeOnUpdate();
            $table->unsignedInteger('tag_id');
            $table->primary(['order_id', 'tag_id']);
        });

        DB::table('customers')->insert(['name' => 'seeded', 'uuid' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', 'points' => 1, 'level' => 1]);
    }
};
