<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::connection('sqlite')->create('orders', function ($t) {
        $t->id();
        $t->string('email');
        $t->string('status');
        $t->decimal('total', 10, 2);
        $t->timestamps();
        $t->softDeletes();
    });
    $this->out = sys_get_temp_dir() . '/dblens_make_' . uniqid();
    File::makeDirectory($this->out, 0755, true);
});

afterEach(function () {
    Schema::connection('sqlite')->dropIfExists('orders');
    File::deleteDirectory($this->out);
});

it('make-model generates a model with fillable, casts and SoftDeletes', function () {
    $this->artisan('dblens:make-model', ['table' => 'orders', '--path' => $this->out])->assertExitCode(0);

    $code = File::get($this->out . '/Order.php');
    expect($code)->toContain('class Order extends Model')
        ->toContain('use Illuminate\Database\Eloquent\SoftDeletes;')
        ->toContain('use HasFactory, SoftDeletes;')
        ->toContain("'total' => 'decimal:2'")
        ->toContain("protected \$fillable = ['email', 'status', 'total']");
});

it('make-factory generates Faker definitions for the fillable columns', function () {
    $this->artisan('dblens:make-factory', ['table' => 'orders', '--path' => $this->out])->assertExitCode(0);

    $code = File::get($this->out . '/OrderFactory.php');
    expect($code)->toContain('class OrderFactory extends Factory')
        ->toContain("'email' => fake()->safeEmail()")
        ->toContain("'total' => fake()->randomFloat(2, 0, 1000)");
});

it('make-seeder generates a seeder that calls the factory', function () {
    $this->artisan('dblens:make-seeder', ['table' => 'orders', '--count' => 25, '--path' => $this->out])->assertExitCode(0);

    $code = File::get($this->out . '/OrderSeeder.php');
    expect($code)->toContain('class OrderSeeder extends Seeder')
        ->toContain('Order::factory()->count(25)->create();');
});

it('leaves out the connection\'s table prefix, which Laravel adds itself', function () {
    config(['database.connections.sqlite.prefix' => 'wp_']);
    Illuminate\Support\Facades\DB::purge('sqlite');
    Schema::create('teams', fn ($t) => $t->id());
    Schema::create('users', function ($t) { $t->id(); $t->string('password'); $t->foreignId('team_id')->constrained('teams'); });
    foreach (['migration', 'model', 'factory', 'seeder'] as $what) $this->artisan("dblens:make-{$what}", ['table' => 'wp_users', '--path' => $this->out])->assertExitCode(0);

    $migration = File::get(File::glob("{$this->out}/*_create_users_table.php")[0]);
    expect($migration)->toContain("Schema::create('users'")->toContain("->on('teams')")->toContain("dropIfExists('users')")->not->toContain('wp_');
    expect(File::get("{$this->out}/User.php"))->toContain('class User extends Model')->not->toContain('$table');
    expect(File::exists("{$this->out}/UserFactory.php"))->toBeTrue()->and(File::exists("{$this->out}/UserSeeder.php"))->toBeTrue();

    // A model's casts belong to the prefixed table too.
    File::makeDirectory("{$this->out}/models");
    File::put("{$this->out}/models/PrefixedUser.php", '<?php namespace DbLensPrefixed; class PrefixedUser extends \Illuminate\Database\Eloquent\Model { protected $table = "users"; protected $casts = ["password" => "hashed"]; }');
    require "{$this->out}/models/PrefixedUser.php";
    config(['dblens.models_path' => "{$this->out}/models", 'dblens.models_namespace' => 'DbLensPrefixed']);
    Illuminate\Support\Facades\DB::table('teams')->insert(['id' => 1]);
    app(MahmoudMhamed\DbLens\Services\RowEditor::class)->insert('sqlite', 'wp_users', ['password' => 'plain', 'team_id' => 1]);
    expect(Illuminate\Support\Facades\DB::table('users')->value('password'))->toStartWith('$2y$');
});
