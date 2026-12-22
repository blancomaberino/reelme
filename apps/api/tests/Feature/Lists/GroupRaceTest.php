<?php

use App\Models\PlaceList;
use App\Models\User;
use App\Services\Gdpr\UserDataPurger;
use App\Services\Moderation\BanUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two real connections. The people and groups are COMMITTED, or the second
 * connection could not see them, so every test clears up after itself.
 */

/** Run `$work` with every model on the second connection. */
function onOther(Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('other');
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

beforeEach(function () {
    config(['database.connections.other' => config('database.connections.'.config('database.default'))]);
    [$this->ana, $this->beto, $this->eva] = onOther(fn () => User::factory()->count(3)->create()->modelKeys());
    $this->group = function (string $name): int {
        return onOther(function () use ($name): int {
            $group = PlaceList::factory()->create(['user_id' => $this->ana, 'name' => $name, 'is_group' => true]);
            $group->members()->create(['user_id' => $this->beto]);
            $group->members()->create(['user_id' => $this->eva]);

            return $group->id;
        });
    };
    DB::statement("SET LOCAL lock_timeout = '3s'");
});

afterEach(function () {
    // This connection still holds what it changed: let go before deleting it.
    DB::rollBack();
    $other = DB::connection('other');
    $other->rollBack();
    $other->table('place_lists')->whereIn('user_id', [$this->ana, $this->beto, $this->eva])->delete();
    $other->table('users')->whereIn('id', [$this->ana, $this->beto, $this->eva])->delete();
    DB::purge('other');
    // The one RefreshDatabase is about to roll back.
    DB::beginTransaction();
});

it('never leaves a group with an heir whose own ban is landing', function (string $first, string $second) {
    $id = ($this->group)('Viaje');
    $ban = fn (string $who) => app(BanUser::class)->handle(User::query()->findOrFail($this->{$who}));

    // The first ban has done everything but commit.
    DB::connection('other')->beginTransaction();
    onOther(fn () => $ban($first));

    DB::statement("SET LOCAL lock_timeout = '300ms'");
    $waited = false;
    try {
        $ban($second);
    } catch (QueryException $e) {
        $waited = str_contains($e->getMessage(), 'lock timeout');
    }
    DB::connection('other')->commit();
    $waited && $ban($second);

    // Beto is the oldest member, and as banned as Ana.
    expect(PlaceList::query()->findOrFail($id)->user_id)->toBe($this->eva)
        ->and(User::query()->whereKey([$this->ana, $this->beto])->exists())->toBeFalse()
        ->and($waited)->toBeTrue();
})->with(['the heir first' => ['beto', 'ana'], 'the owner first' => ['ana', 'beto']]);

it('bans an owner who is deleting one of their groups at that moment', function () {
    [$deleted, $kept] = [($this->group)('Se va'), ($this->group)('Queda')];
    $c = config('database.connections.other');
    $request = pg_connect("host={$c['host']} port={$c['port']} dbname={$c['database']} user={$c['username']} password={$c['password']}", PGSQL_CONNECT_FORCE_NEW);
    pg_query($request, 'BEGIN');
    pg_query($request, "DELETE FROM place_lists WHERE id = {$deleted}");
    // Commits by itself a moment later, while the ban below is waiting for the row.
    pg_send_query($request, 'SELECT pg_sleep(0.5); COMMIT');

    try {
        app(BanUser::class)->handle(User::query()->findOrFail($this->ana));

        expect(User::query()->whereKey($this->ana)->exists())->toBeFalse()
            ->and(PlaceList::query()->whereKey($deleted)->exists())->toBeFalse()
            ->and(PlaceList::query()->findOrFail($kept)->user_id)->toBe($this->beto);
    } finally {
        while (pg_get_result($request)) {
        }
        pg_close($request);
    }
});

it('waits its turn before an erasure touches anything a ban could be waiting for', function () {
    DB::connection('other')->beginTransaction();
    onOther(fn () => app(BanUser::class)->handle(User::query()->findOrFail($this->beto)));
    $ana = User::query()->findOrFail($this->ana);
    DB::statement("SET LOCAL lock_timeout = '300ms'");
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(update|delete|insert)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(UserDataPurger::class)->purge($ana))->toThrow(QueryException::class, 'lock timeout')
        ->and($writes)->toBe([]);
});
